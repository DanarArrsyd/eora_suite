<?php

use App\Modules\Planning\Mps\MpsEngine;
use App\Modules\Planning\Mps\WorkingDays;

/*
 * A1 / doc 39 slice 3 (D-141, D-156): the MPS nets supply per owner. 2026-10-05 is the Monday of ISO week 41.
 * Customers: DPM (code DPM) and SJM (code SJM); company stock is `COMPANY`.
 */

function ownerItem(array $overrides = []): array
{
    return [...['onHand' => '0', 'outOfScope' => '0', 'safetyStock' => null, 'leadTimeDays' => null, 'owners' => [], 'demands' => [], 'supplies' => []], ...$overrides];
}

function demandOf(string $customer, string $key, string $date, string $qty, string $kind = 'FIRM'): array
{
    return ['key' => $key, 'kind' => $kind, 'date' => $date, 'qty' => $qty, 'customer' => $customer, 'customerCode' => $customer];
}

function stockOf(string $onHand, string $outOfScope = '0'): array
{
    return ['onHand' => $onHand, 'outOfScope' => $outOfScope];
}

/** @return array<string, float> week => planned quantity */
function weekly(array $plan): array
{
    return array_column(array_map(static fn (array $o) => [$o['weekStart'], (float) $o['qty']], $plan['plannedOrders']), 1, 0);
}

function ownerPlan(array $item): array
{
    return (new MpsEngine(new WorkingDays))->plan(ownerItem($item), '2026-10-05', 12, '2026-10-05');
}

it('acceptance 2: customer-owned FG never covers another customer', function () {
    $plan = ownerPlan([
        'onHand' => '100',
        'owners' => ['DPM' => stockOf('100')],
        'demands' => [demandOf('SJM', 'sjm-1', '2026-10-06', '80')],
    ]);

    // DPM's 100 stays DPM's: SJM's 80 is planned
    expect(weekly($plan))->toBe(['2026-10-05' => 80.0])
        ->and((float) $plan['owners']['DPM']['closing'])->toBe(100.0)
        ->and((float) $plan['owners']['SJM']['short'])->toBe(80.0)
        ->and((float) $plan['owners']['SJM']['fromCompany'])->toBe(0.0);
});

it('D-1: a customer uses its own stock first, then company stock', function () {
    $plan = ownerPlan([
        'onHand' => '150',
        'owners' => ['COMPANY' => stockOf('100'), 'DPM' => stockOf('50')],
        'demands' => [demandOf('DPM', 'dpm-1', '2026-10-06', '120')],
    ]);

    expect(weekly($plan))->toBe([])
        ->and((float) $plan['owners']['DPM']['fromOwn'])->toBe(50.0)
        ->and((float) $plan['owners']['DPM']['fromCompany'])->toBe(70.0)
        ->and((float) $plan['owners']['COMPANY']['closing'])->toBe(30.0);
});

it('acceptance 1 / D-2: two customers share company stock earliest due first, then customer code; totals counted once', function () {
    $plan = ownerPlan([
        'onHand' => '100',
        'owners' => ['COMPANY' => stockOf('100')],
        'demands' => [
            demandOf('SJM', 'sjm-1', '2026-10-07', '60'),
            demandOf('SJM', 'sjm-0', '2026-10-06', '30'),
            demandOf('DPM', 'dpm-0', '2026-10-06', '30'),
        ],
    ]);

    // Tue: DPM 30 then SJM 30 (same day, code order); Wed: SJM 60 gets the last 40, 20 short
    expect((float) $plan['owners']['DPM']['fromCompany'])->toBe(30.0)
        ->and((float) $plan['owners']['SJM']['fromCompany'])->toBe(70.0)
        ->and((float) $plan['owners']['SJM']['short'])->toBe(20.0)
        ->and((float) $plan['owners']['COMPANY']['fromOwn'])->toBe(100.0)
        ->and(weekly($plan))->toBe(['2026-10-05' => 20.0])
        ->and($plan['plannedOrders'][0]['pegs'])->toBe([['demand' => 'sjm-1', 'qty' => '20.000000']]);
});

it('acceptance 4: paired blanking surplus of DPM stays DPM\'s and covers only DPM demand', function () {
    // 360 LH made from DPM coil, DPM needs 350 now and 10 later; SJM needs 10 of the same part
    $plan = ownerPlan([
        'onHand' => '360',
        'owners' => ['DPM' => stockOf('360')],
        'demands' => [
            demandOf('DPM', 'dpm-1', '2026-10-06', '350'),
            demandOf('SJM', 'sjm-1', '2026-10-07', '10'),
            demandOf('DPM', 'dpm-2', '2026-10-13', '10'),
        ],
    ]);

    expect((float) $plan['owners']['SJM']['short'])->toBe(10.0)
        ->and((float) $plan['owners']['DPM']['short'])->toBe(0.0)
        ->and((float) $plan['owners']['DPM']['fromOwn'])->toBe(360.0)
        ->and(weekly($plan))->toBe(['2026-10-05' => 10.0]);
});

it('D-5: safety stock is held in company stock only, never in a customer\'s', function () {
    $plan = ownerPlan([
        'onHand' => '200',
        'safetyStock' => '50',
        'owners' => ['COMPANY' => stockOf('20'), 'DPM' => stockOf('180')],
        'demands' => [demandOf('DPM', 'dpm-1', '2026-10-06', '100')],
    ]);

    // company 20 − safety 50 = −30 short on day one; DPM's 180 is not used to restore it
    expect(weekly($plan))->toBe(['2026-10-05' => 30.0])
        ->and($plan['plannedOrders'][0]['pegs'][0]['demand'])->toBeNull()
        ->and((float) $plan['owners']['DPM']['closing'])->toBe(80.0)
        ->and((float) $plan['owners']['COMPANY']['opening'])->toBe(-30.0)
        ->and((float) $plan['owners']['COMPANY']['short'])->toBe(30.0);
});

it('supply arrives in its owner\'s pool: a customer-bound WO output covers only that customer', function () {
    $plan = ownerPlan([
        'supplies' => [['key' => 'WO-1', 'kind' => 'WORK_ORDER', 'date' => '2026-10-06', 'qty' => '100', 'owner' => 'DPM']],
        'demands' => [demandOf('SJM', 'sjm-1', '2026-10-07', '40'), demandOf('DPM', 'dpm-1', '2026-10-08', '40')],
    ]);

    expect((float) $plan['owners']['SJM']['short'])->toBe(40.0)
        ->and((float) $plan['owners']['DPM']['fromOwn'])->toBe(40.0)
        ->and((float) $plan['owners']['DPM']['receipts'])->toBe(100.0)
        ->and(weekly($plan))->toBe(['2026-10-05' => 40.0]);
});

it('acceptance 6: a QC release of a customer\'s output keeps that customer\'s coverage, never another\'s', function () {
    $plan = ownerPlan([
        'supplies' => [['key' => 'QC_RELEASED', 'kind' => 'QC_RELEASED', 'date' => '2026-10-05', 'qty' => '30', 'owner' => 'DPM']],
        'demands' => [demandOf('SJM', 'sjm-1', '2026-10-06', '30')],
    ]);

    expect(weekly($plan))->toBe(['2026-10-05' => 30.0])
        ->and((float) $plan['owners']['DPM']['closing'])->toBe(30.0);
});

it('without customer stock the owner plan equals the aggregate plan', function () {
    $owned = ownerPlan([
        'onHand' => '240',
        'owners' => ['COMPANY' => stockOf('240')],
        'demands' => [demandOf('DPM', 'a', '2026-10-06', '200'), demandOf('SJM', 'b', '2026-10-13', '300')],
        // a WO cut from DPM's delivery without a production customer is company supply (D-156)
        'supplies' => [['key' => 'WO-1', 'kind' => 'WORK_ORDER', 'date' => '2026-10-12', 'qty' => '100', 'owner' => 'COMPANY']],
    ]);
    $aggregate = (new MpsEngine(new WorkingDays))->plan(ownerItem([
        'onHand' => '240',
        'owners' => null,
        'demands' => [['key' => 'a', 'kind' => 'FIRM', 'date' => '2026-10-06', 'qty' => '200'], ['key' => 'b', 'kind' => 'FIRM', 'date' => '2026-10-13', 'qty' => '300']],
        'supplies' => [['key' => 'WO-1', 'kind' => 'WORK_ORDER', 'date' => '2026-10-12', 'qty' => '100']],
    ]), '2026-10-05', 12, '2026-10-05');

    expect(weekly($owned))->toBe(weekly($aggregate))
        ->and(array_column($owned['buckets'], 'closing'))->toBe(array_column($aggregate['buckets'], 'closing'));
});

it('D-2: past-due demand is served before newer demand of an earlier customer code', function () {
    $plan = ownerPlan([
        'onHand' => '50',
        'owners' => ['COMPANY' => stockOf('50')],
        'demands' => [demandOf('DPM', 'dpm-today', '2026-10-05', '50'), demandOf('SJM', 'sjm-late', '2026-10-01', '50')],
    ]);

    expect((float) $plan['owners']['SJM']['fromCompany'])->toBe(50.0)
        ->and((float) $plan['owners']['DPM']['short'])->toBe(50.0);
});

it('D-3: a customer without top-up never takes company stock; its shortage is pegged to its own demand', function () {
    $plan = ownerPlan([
        'onHand' => '100',
        'owners' => ['COMPANY' => stockOf('100'), 'DPM' => stockOf('20')],
        'demands' => [demandOf('DPM', 'dpm-1', '2026-10-06', '50'), demandOf('SJM', 'sjm-1', '2026-10-06', '40')],
        'noTopUp' => ['DPM'],
    ]);

    expect((float) $plan['owners']['DPM']['fromOwn'])->toBe(20.0)
        ->and((float) $plan['owners']['DPM']['fromCompany'])->toBe(0.0)
        ->and((float) $plan['owners']['DPM']['short'])->toBe(30.0)
        ->and((float) $plan['owners']['SJM']['fromCompany'])->toBe(40.0)
        ->and((float) $plan['owners']['COMPANY']['closing'])->toBe(60.0)
        ->and($plan['plannedOrders'][0]['pegs'])->toBe([['demand' => 'dpm-1', 'qty' => '30.000000']]);
});

it('D-3: with top-up allowed the same customer takes company stock', function () {
    $plan = ownerPlan([
        'onHand' => '100',
        'owners' => ['COMPANY' => stockOf('100'), 'DPM' => stockOf('20')],
        'demands' => [demandOf('DPM', 'dpm-1', '2026-10-06', '50')],
    ]);

    expect(weekly($plan))->toBe([])
        ->and((float) $plan['owners']['DPM']['fromCompany'])->toBe(30.0);
});
