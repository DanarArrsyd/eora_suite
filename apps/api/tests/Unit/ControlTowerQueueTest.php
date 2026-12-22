<?php

declare(strict_types=1);

use App\Modules\Planning\ControlTower\OverviewController;

it('keeps the overdue review in the exception queue behind ten older deliveries, in due-date order (D-162 U-5)', function () {
    $row = fn (string $type, string $due) => ['type' => $type, 'dueDate' => $due, 'qty' => 1.0];
    $deliveries = array_map(fn (int $d) => $row('DELIVERY_AT_RISK', sprintf('2026-12-%02d', $d)), range(1, 12));
    $queue = OverviewController::queue([$row('UNPLANNED_REVIEW_OVERDUE', '2026-12-20'), ...$deliveries]);
    expect($queue)->toHaveCount(10)->and($queue[0]['dueDate'])->toBe('2026-12-01')->and($queue[9]['type'])->toBe('UNPLANNED_REVIEW_OVERDUE');
    expect(OverviewController::queue([...$deliveries, $row('UNPLANNED_REVIEW_OVERDUE', '2026-11-30')])[0]['type'])->toBe('UNPLANNED_REVIEW_OVERDUE');
    expect(OverviewController::queue($deliveries))->toHaveCount(10);
});
