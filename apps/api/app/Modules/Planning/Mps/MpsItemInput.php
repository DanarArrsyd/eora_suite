<?php

declare(strict_types=1);

namespace App\Modules\Planning\Mps;

use LogicException;

/** The inputs of one FG item of an MPS calculation (MpsInputs), quantities as decimal strings. */
final class MpsItemInput
{
    /** @var numeric-string */
    public string $onHand = '0';

    /** @var numeric-string */
    public string $outOfScope = '0';

    /** @var ?numeric-string */
    public ?string $safetyStock = null;

    /** @var numeric-string */
    public string $pendingQc = '0';

    public ?int $leadTimeDays = null;

    /** @var array<string, array{onHand: numeric-string, outOfScope: numeric-string}> stock per owner (`COMPANY` or a customer id) */
    public array $owners = [];

    /** @var list<array{key: string, kind: 'FIRM'|'FORECAST'|'REPLACEMENT', date: string, qty: numeric-string, customer?: ?string, customerCode?: ?string}> */
    public array $demands = [];

    /** @var list<array{key: string, kind: string, date: string, qty: numeric-string, owner?: string}> */
    public array $supplies = [];

    /** @var list<string> customers whose demand company stock may not cover (D-3: they supply this material, no top-up) */
    public array $noTopUp = [];

    public function __construct(public readonly string $itemId, public readonly string $uomId) {}

    /** @return numeric-string */
    public static function num(mixed $value): string
    {
        $text = is_scalar($value) ? (string) $value : '';

        return is_numeric($text) ? $text : throw new LogicException("Not a quantity: {$text}");
    }

    /**
     * Adds stock of one owner (on hand, or allocated outside the horizon) to the item and to that owner.
     *
     * @param  'onHand'|'outOfScope'  $field
     * @param  numeric-string  $qty
     */
    public function addStock(string $owner, string $field, string $qty): void
    {
        $this->owners[$owner] ??= ['onHand' => '0', 'outOfScope' => '0'];
        $this->owners[$owner][$field] = bcadd($this->owners[$owner][$field], $qty, 6);
        $this->{$field} = bcadd($this->{$field}, $qty, 6);
    }

    /** True when a customer owns any of the item's supply (D-6 a: the MPS shows a breakdown per owner). */
    public function hasCustomerSupply(): bool
    {
        foreach ($this->owners as $owner => $position) {
            if ($owner !== MpsEngine::COMPANY && (bccomp($position['onHand'], '0', 6) > 0)) {
                return true;
            }
        }
        foreach ($this->supplies as $supply) {
            if (($supply['owner'] ?? MpsEngine::COMPANY) !== MpsEngine::COMPANY) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{onHand: numeric-string, outOfScope: numeric-string, safetyStock: ?numeric-string, leadTimeDays: ?int,
     *               owners: array<string, array{onHand: numeric-string, outOfScope: numeric-string}>,
     *               demands: list<array{key: string, kind: 'FIRM'|'FORECAST'|'REPLACEMENT', date: string, qty: numeric-string, customer?: ?string, customerCode?: ?string}>,
     *               supplies: list<array{key: string, kind: string, date: string, qty: numeric-string, owner?: string}>,
     *               noTopUp: list<string>}
     */
    public function forEngine(): array
    {
        return ['onHand' => $this->onHand, 'outOfScope' => $this->outOfScope, 'safetyStock' => $this->safetyStock, 'leadTimeDays' => $this->leadTimeDays,
            'owners' => $this->owners, 'demands' => $this->demands, 'supplies' => $this->supplies, 'noTopUp' => $this->noTopUp];
    }

    /** @return array<string, mixed> everything, demand, supply and owners in a stable order (the fingerprint) */
    public function snapshot(): array
    {
        $order = static fn (array $a, array $b): int => [$a['kind'], $a['key'], $a['owner'] ?? $a['customer'] ?? ''] <=> [$b['kind'], $b['key'], $b['owner'] ?? $b['customer'] ?? ''];
        $demands = $this->demands;
        $supplies = $this->supplies;
        usort($demands, $order);
        usort($supplies, $order);

        $owners = $this->owners;
        ksort($owners);

        return ['itemId' => $this->itemId, 'uomId' => $this->uomId, 'onHand' => $this->onHand, 'outOfScope' => $this->outOfScope, 'safetyStock' => $this->safetyStock,
            'pendingQc' => $this->pendingQc, 'leadTimeDays' => $this->leadTimeDays, 'owners' => $owners, 'demands' => $demands, 'supplies' => $supplies];
    }
}
