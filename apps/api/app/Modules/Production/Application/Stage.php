<?php

declare(strict_types=1);

namespace App\Modules\Production\Application;

/** One counted process of a work order (A22, D-173): what it takes from the process before it and what it makes for the next. */
final readonly class Stage
{
    public function __construct(
        public string $id,
        public int $no,
        public string $processName,
        public string $operationId,
        public string $workCenterId,
        /** The semi-finished item it makes; null on the last process, which makes the work order's item. */
        public ?string $outputItemId,
        /** The semi-finished item of the process before it; null on the first. */
        public ?string $inputItemId,
        public ?string $nextWorkCenterId,
    ) {}
}
