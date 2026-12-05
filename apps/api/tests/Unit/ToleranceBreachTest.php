<?php

declare(strict_types=1);

use App\Modules\Traceability\Variance\WorkOrderReconciler as R;

/* ADR-0005 breach = |v| > abs AND |v| ÷ base > pct, compared unrounded (Codex on #109); strict default without tolerance. */

it('compares the percentage unrounded: 1,004 of 100,000 pcs breaches 1,000 pcs and 1.00 %', function () {
    $tol = ['abs' => '1000', 'pct' => '1.00', 'from' => 'tenant'];
    expect(R::breach('1004', '100000', $tol, '0', true))->toBeTrue()
        ->and(R::breach('1000', '100000', $tol, '0', true))->toBeFalse()
        ->and(R::breach('-1004', '100000', $tol, '0', true))->toBeTrue()
        // both limits: above the amount but within the percentage is no breach
        ->and(R::breach('1004', '1000000', $tol, '0', true))->toBeFalse();
});

it('applies the strict default and never goes below the measurement floor', function () {
    expect(R::breach('1', '100', null, '0', true))->toBeTrue()->and(R::breach('0', '100', null, '0', true))->toBeFalse()
        ->and(R::breach('0.2', '48', null, '0.2', false))->toBeFalse()->and(R::breach('0.21', '48', null, '0.2', false))->toBeTrue()
        // a configured amount below the floor is raised to it
        ->and(R::breach('0.3', '1', ['abs' => '0.1', 'pct' => '1', 'from' => 'item'], '0.4', false))->toBeFalse();
});
