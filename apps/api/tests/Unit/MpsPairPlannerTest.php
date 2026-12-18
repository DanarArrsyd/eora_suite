<?php

use App\Modules\Planning\Mps\MpsEngine;
use App\Modules\Planning\Mps\MpsItemInput;
use App\Modules\Planning\Mps\MpsPairPlanner;
use App\Modules\Planning\Mps\WorkingDays;

/*
 * A16 PR-2 (doc 53, D-164 R-6): two finished parts made by one operation, netted apart and planned together.
 * 2026-10-05 is the Monday of ISO week 41.
 */

/** @param  list<array{0: string, 1: string, 2: string}>  $demands  key, date, quantity */
function pairSide(string $id, array $demands, string $onHand = '0', ?string $safety = null, ?int $lead = null): MpsItemInput
{
    $in = new MpsItemInput($id, 'PCS');
    $in->addStock(MpsEngine::COMPANY, 'onHand', $onHand);
    $in->safetyStock = $safety;
    $in->leadTimeDays = $lead;
    foreach ($demands as [$key, $date, $qty]) {
        $in->demands[] = ['key' => $key, 'kind' => 'FIRM', 'date' => $date, 'qty' => $qty];
    }

    return $in;
}

function pairPlan(MpsItemInput $main, MpsItemInput $second, ?callable $recipe = null): array
{
    $days = new WorkingDays;

    return (new MpsPairPlanner(new MpsEngine($days), $days))->plan($main, $second, '2026-10-05', 12, '2026-10-05',
        $recipe ?? static fn (string $day): array => ['id' => 'RV', 'perCycle' => '19']);
}

/** @return list<float> closing balance of the first weeks */
function pairClosing(array $plan, int $weeks = 3): array
{
    return array_map(static fn (array $b) => (float) $b['closing'], array_slice($plan['buckets'], 0, $weeks));
}

it('makes one order per week for the larger side in whole cycles, due on the earlier day, and carries the surplus of each side on', function () {
    $p = pairPlan(
        pairSide('RH', [['rh1', '2026-10-08', '100'], ['rh2', '2026-10-13', '60']], lead: 1),
        pairSide('LH', [['lh1', '2026-10-07', '150'], ['lh2', '2026-10-13', '40']], onHand: '10'),
    );
    // week 41: RH 100, LH 140 → 8 cycles = 152, due on LH's Wednesday; left RH 52, LH 12; week 42: RH 8, LH 28 → 2 cycles = 38
    expect(array_map(static fn (array $o) => [$o['weekStart'], $o['qty'], $o['dueDate'], $o['startDate']], $p['orders']))->toBe([
        ['2026-10-05', '152', '2026-10-07', '2026-10-06'],
        ['2026-10-12', '38', '2026-10-13', '2026-10-12'],
    ])->and($p['main']['plannedOrders'])->toBe([])->and($p['second']['plannedOrders'])->toBe([])
        ->and(pairClosing($p['main']))->toBe([52.0, 30.0, 30.0])
        ->and(pairClosing($p['second']))->toBe([12.0, 10.0, 10.0])
        ->and(array_map(static fn (array $g) => [$g['demand'], (float) $g['qty']], $p['orders'][0]['pegs']))->toBe([['rh1', 100.0], ['lh1', 140.0]])
        // each side keeps its own net requirement
        ->and((float) $p['main']['buckets'][0]['planned'])->toBe(100.0)->and((float) $p['second']['buckets'][0]['planned'])->toBe(140.0);
});

it('plans the other side from what the pair already made, and the safety stock of both sides as one peg', function () {
    $p = pairPlan(pairSide('RH', [], safety: '20'), pairSide('LH', [['lh', '2026-10-20', '15']], safety: '5'));
    expect($p['orders'])->toHaveCount(1)->and($p['orders'][0]['qty'])->toBe('38')
        ->and(array_map(static fn (array $g) => [$g['demand'], (float) $g['qty']], $p['orders'][0]['pegs']))->toBe([[null, 20.0]]);
});

it('plans a week apart while no paired routing is in force on its start', function () {
    $p = pairPlan(
        pairSide('RH', [['rh1', '2026-10-06', '30'], ['rh2', '2026-10-13', '30']]),
        pairSide('LH', [['lh1', '2026-10-06', '10'], ['lh2', '2026-10-13', '50']]),
        static fn (string $day): ?array => $day < '2026-10-12' ? null : ['id' => 'RV', 'perCycle' => '25'],
    );
    expect(array_map(static fn (array $o) => [$o['weekStart'], (float) $o['qty']], $p['main']['plannedOrders']))->toBe([['2026-10-05', 30.0]])
        ->and(array_map(static fn (array $o) => [$o['weekStart'], (float) $o['qty']], $p['second']['plannedOrders']))->toBe([['2026-10-05', 10.0]])
        ->and(array_map(static fn (array $o) => [$o['weekStart'], $o['qty']], $p['orders']))->toBe([['2026-10-12', '50']]);
});
