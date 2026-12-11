<?php

declare(strict_types=1);

namespace App\Modules\Planning\Mps;

/**
 * What the MPS netting did with one owner's stock of an item (D-156): its opening (company: after safety stock), what
 * arrived, its customer's demand, covered from its own stock (for the company: what its stock served, to anyone) and from
 * company stock (customers only), what stayed short (for the company: safety stock to restore), and its closing. Quantities are decimal strings (scale 6).
 */
final class MpsOwnerPosition
{
    /** @var numeric-string */
    public string $receipts = '0';

    /** @var numeric-string */
    public string $demand = '0';

    /** @var numeric-string */
    public string $fromOwn = '0';

    /** @var numeric-string */
    public string $fromCompany = '0';

    /** @var numeric-string */
    public string $short = '0';

    /** @var numeric-string */
    public string $closing = '0';

    /** @param  numeric-string  $opening */
    public function __construct(public readonly string $opening = '0') {}

    /** @return array{opening: numeric-string, receipts: numeric-string, demand: numeric-string, fromOwn: numeric-string, fromCompany: numeric-string, short: numeric-string, closing: numeric-string} */
    public function toArray(): array
    {
        return ['opening' => $this->opening, 'receipts' => $this->receipts, 'demand' => $this->demand, 'fromOwn' => $this->fromOwn,
            'fromCompany' => $this->fromCompany, 'short' => $this->short, 'closing' => $this->closing];
    }
}
