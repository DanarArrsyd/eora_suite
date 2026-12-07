<?php

declare(strict_types=1);

use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * M5 exit (doc 34 §6 item 1): doc 23 #54, #55, #56 and #59 as the MPS reads its supply, through the API on real ledger
 * stock. qcFixture: a WO of 100 posted 90 good (Pending QC), 5 rework, 3 reject; quality then releases 60 of the 90.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
});

it('#54 (D-134) Pending QC is provisional supply on today; #55 QC released is dated supply on today; #56 only the WO remainder is supply; #59 another plant sees none of it', function () {
    $f = qcFixture($this, $this->t);
    qcDispose($this, $f['pending'], [['outcome' => 'RELEASE', 'qty' => '60']])->assertCreated();
    rtSwitch($this, $this->t, 'PPC');
    // a safety stock of 1000 is the requirement to net against (G-MPS-2): no customer demand is needed
    spa($this)->postJson('/api/v1/planning/plan-parameters', ['plantId' => $f['plant'], 'itemId' => $f['item']['id'], 'safetyStock' => '1000'])->assertCreated();
    $item = spa($this)->postJson('/api/v1/planning/mps-versions', ['plantId' => $f['plant']])->assertCreated()->json('data.items.0');
    $supply = collect($item['supplies'])->mapWithKeys(fn (array $s) => [$s['kind'] => [$s['qty'], $s['date']]])->all();

    // #54 as amended by D-134: the 30 still Pending QC are provisional supply dated today (shown on their own)
    expect($item['pendingQc'])->toBe('30')
        ->and($supply['PENDING_QC'])->toBe(['30', $f['today']])
        // #55: QC released not yet received is dated supply; no expected receipt date is kept, so it counts from today
        ->and($supply['QC_RELEASED'])->toBe(['60', $f['today']])
        // #56: the WO of 100 contributes its remainder 10; its 90 good sit only in their stage classes above
        ->and($supply['WORK_ORDER'][0])->toBe('10');

    // and they are netted: the safety stock of 1000 is short from the first day (opening −1000); today's 30 Pending QC and
    // 60 QC released cover 90 of it, so the planned order due today is 910 (940 if Pending QC were left out)
    expect($item['buckets'][0]['opening'])->toBe('-1000')
        ->and([$item['plannedOrders'][0]['qty'], $item['plannedOrders'][0]['dueDate']])->toBe(['910', $f['today']]);

    // #59: FG, QC stock and WOs of plant 1 are never supply of plant 2
    [, $plant2] = $this->t['plants'];
    spa($this)->postJson('/api/v1/planning/plan-parameters', ['plantId' => $plant2, 'itemId' => $f['item']['id'], 'safetyStock' => '1000'])->assertCreated();
    $other = spa($this)->postJson('/api/v1/planning/mps-versions', ['plantId' => $plant2])->assertCreated()->json('data.items.0');
    expect([$other['onHand'], $other['pendingQc'], $other['supplies']])->toBe(['0', '0', []]);
})->group('integration', 'planning');
