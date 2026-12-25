<?php

declare(strict_types=1);

use App\Modules\Planning\Routing\StagePlan;

/* A22 PR-2 task 1 (doc 58 §4.2, §4.4, D-173, D-174): the plan of every process from a quantity and the leftovers. */

function spLine(string $per, bool $sheet = false, ?string $perSheet = null): array
{
    return ['line' => 'L', 'per' => $per, 'sheet' => $sheet, 'perSheet' => $perSheet];
}

/** @return array{0: list<string>, 1: list<list<string>>, 2: list<string>, 3: array<string, string>} plans, needs, from stock, what is left */
function spPlan(string $qty, array $stages, array $left = [], array $owners = ['COMPANY']): array
{
    $n = static fn (string $q): string => rtrim(rtrim(bcadd($q, '0', 6), '0'), '.');
    $plan = StagePlan::of($qty, $stages, $left, $owners);

    return [array_map(fn (array $s) => $n($s['planned']), $plan), array_map(fn (array $s) => array_map(fn (array $x) => $n($x['qty']), $s['needs']), $plan),
        array_map(fn (array $s) => $n(array_reduce($s['fromStock'], fn (string $t, string $q) => bcadd($t, $q, 6), '0')), $plan), array_map($n, $left)];
}

it('plans each process from the last one back', function (string $qty, array $stages, array $left, array $expected) {
    expect(spPlan($qty, $stages, $left))->toBe($expected);
})->with([
    'the example of the owner: 200 left' => ['1000', [['output' => 'BLK', 'lines' => [spLine('0.5')]], ['output' => null, 'lines' => []]], ['COMPANY|BLK' => '200'],
        [['800', '1000'], [['400'], []], ['0', '200'], ['COMPANY|BLK' => '0']]],
    'whole sheets, the next process keeps its need' => ['800', [['output' => 'BLK', 'lines' => [spLine('0.076923', true, '13')]], ['output' => null, 'lines' => []]], [],
        [['806', '800'], [['62'], []], ['0', '0'], []]],
    'sheets after the leftover' => ['1000', [['output' => 'BLK', 'lines' => [spLine('0.076923', true, '13')]], ['output' => null, 'lines' => [spLine('1')]]], ['COMPANY|BLK' => '200'],
        [['806', '1000'], [['62'], ['1000']], ['0', '200'], ['COMPANY|BLK' => '0']]],
    'exactly whole sheets stay' => ['806', [['output' => 'BLK', 'lines' => [spLine('0.076923', true, '13')]], ['output' => null, 'lines' => []]], [], [['806', '806'], [['62'], []], ['0', '0'], []]],
    'the leftover is enough' => ['150', [['output' => 'BLK', 'lines' => [spLine('0.5')]], ['output' => null, 'lines' => []]], ['COMPANY|BLK' => '200'],
        [['0', '150'], [['0'], []], ['0', '150'], ['COMPANY|BLK' => '50']]],
    'leftovers of two processes' => ['1000', [['output' => 'BLK', 'lines' => [spLine('0.5')]], ['output' => 'BND', 'lines' => []], ['output' => null, 'lines' => []]], ['COMPANY|BLK' => '100', 'COMPANY|BND' => '300'],
        [['600', '700', '1000'], [['300'], [], []], ['0', '100', '300'], ['COMPANY|BLK' => '0', 'COMPANY|BND' => '0']]],
    'one process, sheets' => ['806', [['output' => null, 'lines' => [spLine('0.076923', true, '13')]]], [], [['806'], [['62']], ['0'], []]],
    'a sheet without a conversion' => ['800', [['output' => 'BLK', 'lines' => [spLine('0.081', true)]], ['output' => null, 'lines' => []]], [], [['800', '800'], [['65'], []], ['0', '0'], []]],
    'coil is not rounded' => ['801', [['output' => null, 'lines' => [spLine('0.5')]]], [], [['801'], [['400.5']], ['0'], []]],
    'somebody else\'s leftover is not used' => ['100', [['output' => 'BLK', 'lines' => []], ['output' => null, 'lines' => []]], ['OTHER|BLK' => '60'], [['100', '100'], [[], []], ['0', '0'], ['OTHER|BLK' => '60']]],
]);

it('takes the customer\'s own leftover first, then the company\'s', function () {
    $left = ['CUST|BLK' => '60', 'COMPANY|BLK' => '100'];
    $plan = StagePlan::of('100', [['output' => 'BLK', 'lines' => []], ['output' => null, 'lines' => []]], $left, ['CUST', 'COMPANY']);
    expect(array_map(floatval(...), $plan[1]['fromStock']))->toBe(['CUST' => 60.0, 'COMPANY' => 40.0])->and((float) $left['COMPANY|BLK'])->toBe(60.0);
});

it('makes a work order for whole sheets only when its last process uses them (D-174)', function () {
    $sheet = ['output' => null, 'lines' => [spLine('0.076923', true, '13')]];
    $coil = ['output' => null, 'lines' => [spLine('0.5')]];
    expect((float) StagePlan::whole('800', [$sheet]))->toBe(806.0)->and((float) StagePlan::whole('806', [$sheet]))->toBe(806.0)->and((float) StagePlan::wholeDown('800', [$sheet]))->toBe(793.0)
        ->and(StagePlan::whole('800', [$coil]))->toBe('800')->and(StagePlan::whole('800', [['output' => 'BLK'] + $sheet, $coil]))->toBe('800')->and(StagePlan::whole('800', []))->toBe('800');
});

it('rounds a quantity once, also with two sheet materials, and down to what stays', function () {
    $stages = [['output' => null, 'lines' => [spLine('0.076923', true, '13'), spLine('0.1', true, '10')]]];
    $up = StagePlan::whole('800', $stages);
    $down = StagePlan::wholeDown('800', $stages);
    expect((float) $up)->toBe(806.0)->and((float) StagePlan::whole($up, $stages))->toBe(806.0)->and((float) StagePlan::whole($down, $stages))->toBe((float) $down)
        // 62 of the one, 81 of the other
        ->and(spPlan($up, $stages)[1])->toBe([['62', '81']]);
});
