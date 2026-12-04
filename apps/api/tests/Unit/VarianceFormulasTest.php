<?php

declare(strict_types=1);

use App\Modules\Traceability\Variance\VarianceFormulas as F;

/*
 * Golden values of doc 02 "Worked scenarios" and ADR-0005 "Worked check" (M5 step 8, D-144).
 */

const COIL_SAMPLE = ['thickness_mm' => '1.2', 'width_mm' => '120', 'density_g_cm3' => '7.85', 'pitch_mm' => '320', 'parts_per_stroke' => '1', 'head_tail_mm' => '1500', 'setup_mm' => '0'];

it('converts coil kg to theoretical pieces through usable length and whole strokes (doc 02 coil sample)', function () {
    // actual: 612.400 kg consumed → L = 541,755.1 mm → T = 1,688
    [$raw, $t] = F::coilT('612.4', COIL_SAMPLE);
    expect($t)->toBe('1688')->and($raw)->toBe('1688.297284');
    // planning estimate for 700 kg: 1,930 strokes, never 700 ÷ 0.32
    expect(F::coilT('700', COIL_SAMPLE)[1])->toBe('1930');
    // more allowance than coil: no negative pieces
    expect(F::coilT('0.001', COIL_SAMPLE)[1])->toBe('0');
    // two cavities: whole strokes × 2
    expect(F::coilT('612.4', ['parts_per_stroke' => '2'] + COIL_SAMPLE)[1])->toBe('3376');
});

it('computes GYV, PvS and UMV of the coil sample: 47 pcs 2.78 %, −17 pcs, 7.610 kg 1.24 %', function () {
    expect(F::gyv('1688', '1641'))->toBe(['47', '2.78']);
    [$eRaw, $e, $pvs, $pct] = F::pvs('1688', '0.97', '1620');
    expect([$eRaw, $e, $pvs, $pct])->toBe(['1637.360000', '1637', '-17', '-1.04']);
    // NG is not subtracted again in PvS: only good pieces against E
    expect(F::umv('612.4', bcmul('1641', '0.29', 6), '128.9'))->toBe(['7.610000', '1.24']);
});

it('converts sheets: 80 sheets × 10 = 800 (GYV 35, 4.38 %); 79 consumed = 790 (GYV 25, 3.16 %); setup sheets come off first', function () {
    $cp = ['blanks_per_sheet' => '10', 'parts_per_blank' => '1', 'setup_sheets' => '0'];
    expect(F::sheetT('80', $cp)[1])->toBe('800')->and(F::gyv('800', '765'))->toBe(['35', '4.38']);
    expect(F::sheetT('77', $cp)[1])->toBe('770')->and(F::gyv('770', '765'))->toBe(['5', '0.65']);
    expect(F::sheetT('79', $cp)[1])->toBe('790')->and(F::gyv('790', '765'))->toBe(['25', '3.16']);
    expect(F::sheetT('80', ['setup_sheets' => '2'] + $cp)[1])->toBe('780');
    // kmi plate grip: 18 blanks per 3.2 × 455 × 1219 sheet
    expect(F::sheetT('20', ['blanks_per_sheet' => '18', 'parts_per_blank' => '1', 'setup_sheets' => '0'])[1])->toBe('360');
    expect(F::sheetKg(['thickness_mm' => '3.2', 'width_mm' => '455', 'length_mm' => '1219', 'density_g_cm3' => '7.85']))->toBe('13.9326824000');
});

it('guards over-reporting above T (default 0 %), rounds percentages half-even and has none without a base', function () {
    expect(F::overReported('1688', '1688'))->toBeFalse()->and(F::overReported('1688', '1689'))->toBeTrue()
        ->and(F::overReported('1000', '1050', '5'))->toBeFalse()->and(F::overReported('1000', '1051', '5'))->toBeTrue();
    expect(F::pct('1', '8'))->toBe('12.50')->and(F::pct('1', '16'))->toBe('6.25')->and(F::pct('0.000625', '0.01'))->toBe('6.25')
        ->and(F::pct('5', '0'))->toBeNull();
    expect(F::floor('-0.5'))->toBe('-1')->and(F::floor('2.999'))->toBe('2');
});
