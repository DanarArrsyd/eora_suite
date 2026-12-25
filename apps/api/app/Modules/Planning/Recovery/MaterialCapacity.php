<?php

declare(strict_types=1);

namespace App\Modules\Planning\Recovery;

use App\Modules\Planning\Mps\MpsItemInput;
use App\Modules\Planning\Mrp\MrpPlanner;
use App\Modules\Planning\Routing\StageItems;
use App\Modules\Planning\Routing\StagePlan;
use App\Modules\Planning\Routing\StageRecipe;
use App\Platform\Database\EoraPostgresConnection;

/**
 * Estimates whole FG PCS from approved BOMs and the uncommitted component stock, kept per owner (D-141, doc 39): the pool is
 * keyed `owner|item`, owner `COMPANY` or a customer id. A customer's part uses that customer's own material first (D-1);
 * company material serves it when the customer never supplied that material or is marked *company may top up* (D-3).
 * Customer material never serves anyone else. A part with several processes takes the leftovers of each process first, and a
 * process that uses sheets whole ones (D-173, D-174).
 *
 * @phpstan-import-type RecipeStage from StageRecipe
 */
final class MaterialCapacity
{
    public const string COMPANY = 'COMPANY';

    /** @var array<string,array<string,true>> customer => materials it supplies (owns a lot of, or announced inbound of) */
    private array $supplied = [];

    /** @var array<string,bool> customer => company may top up */
    private array $topUp = [];

    /** @var array<string,?array<int,array{item:string,type:string,per:string,denominator:?string,decimals:int}>> */
    private array $recipes = [];

    /** @var array<string,array{other:string,yield:numeric-string}> */
    private array $pairedOutputs = [];

    /** @var array<string, list<RecipeStage>> plant|item|date => its processes (D-173); empty: planned from the BOM alone */
    private array $stages = [];

    /** @var array<string,true> */
    public array $warnings = [];

    public function __construct(private readonly MrpPlanner $conversions) {}

    /** Who supplies which material and who may be topped up, read once per calculation. */
    public function loadOwners(EoraPostgresConnection $db): void
    {
        ['supplied' => $this->supplied, 'topUp' => $this->topUp] = self::ownerRules($db);
    }

    /**
     * The owner rules of planning (D-141): a customer supplies a material once it owns a lot of it or announced an inbound
     * of it (D-4); company material tops a customer up only when the customer is marked *company may top up* (D-3).
     *
     * @return array{supplied: array<string,array<string,true>>, topUp: array<string,bool>}
     */
    public static function ownerRules(EoraPostgresConnection $db): array
    {
        $supplied = [];
        foreach ($db->select('select owner_customer_id, item_id from lots where owner_customer_id is not null
                               union select owner_customer_id, item_id from supplier_inbound_lines where owner_customer_id is not null and cancelled_at is null
                               order by 1, 2') as $row) {
            $supplied[(string) $row->owner_customer_id][(string) $row->item_id] = true;
        }
        $topUp = [];
        foreach ($db->select('select id from customers where company_material_topup order by id') as $row) {
            $topUp[(string) $row->id] = true;
        }

        return ['supplied' => $supplied, 'topUp' => $topUp];
    }

    /** @return array{supplied: array<string,array<string,true>>, topUp: array<string,bool>} what the owner rules were read from (fingerprinted) */
    public function ownerInputs(): array
    {
        return ['supplied' => $this->supplied, 'topUp' => $this->topUp];
    }

    /** Whether company material may serve this customer's need of the item (an unattributed need: always). */
    public function companyServes(?string $customer, string $item): bool
    {
        return $customer === null || ! isset($this->supplied[$customer][$item]) || ($this->topUp[$customer] ?? false);
    }

    /**
     * Reserves what one released work order still needs, as it can really be posted: one owner per run (D-135). The
     * customer's own material covers the largest share it can for every component at once; the rest is a company run,
     * from company material where it may serve that customer (D-3).
     *
     * @param  array<string,numeric-string>  $pool
     * @param  array<string,numeric-string>  $needs  component item => quantity still to issue
     */
    public function reserveRun(array &$pool, ?string $customer, array $needs): void
    {
        $needs = array_filter($needs, static fn (string $qty): bool => bccomp($qty, '0', 6) > 0);
        $share = '0';
        if ($customer !== null && $needs !== []) {
            $share = '1';
            foreach ($needs as $item => $qty) {
                $ratio = bcdiv(MpsItemInput::num($pool[$customer.'|'.$item] ?? '0'), $qty, 6);
                $share = bccomp($ratio, $share, 6) < 0 ? $ratio : $share;
            }
        }
        $rests = [];
        foreach ($needs as $item => $qty) {
            $own = bcmul($qty, $share, 6);
            if (bccomp($own, '0', 6) > 0) {
                $pool[$customer.'|'.$item] = bcsub(MpsItemInput::num($pool[$customer.'|'.$item] ?? '0'), $own, 6);
            }
            $rest = bcsub($qty, $own, 6);
            if (bccomp($rest, '0', 6) > 0) {
                $rests[(string) $item] = $rest;
            }
        }
        // the rest is a company run when company material may serve every remaining component (even if short: it keeps what
        // there is committed); otherwise it stays the customer's run and keeps the customer's leftover material committed
        $company = true;
        foreach (array_keys($rests) as $item) {
            $company = $company && $this->companyServes($customer, (string) $item);
        }
        $owner = $company || $customer === null ? self::COMPANY : $customer;
        foreach ($rests as $item => $rest) {
            if ($owner === self::COMPANY && ! $this->companyServes($customer, $item)) {
                continue;
            }
            $available = MpsItemInput::num($pool[$owner.'|'.$item] ?? '0');
            $pool[$owner.'|'.$item] = bccomp($available, $rest, 6) > 0 ? bcsub($available, $rest, 6) : '0';
        }
    }

    /** Takes up to `$need` of the item for the customer: its own material first, then company material where allowed.
     * @param  array<string,numeric-string>  $pool
     * @param  numeric-string  $need
     * @return array{taken: numeric-string, own: bool}
     */
    public function take(array &$pool, ?string $customer, string $item, string $need): array
    {
        $taken = '0';
        $own = false;
        foreach ($customer === null ? [self::COMPANY] : [$customer, self::COMPANY] as $owner) {
            if ($owner === self::COMPANY && ! $this->companyServes($customer, $item)) {
                break;
            }
            $left = bcsub($need, $taken, 6);
            if (bccomp($left, '0', 6) <= 0) {
                break;
            }
            $available = $pool[$owner.'|'.$item] ?? '0';
            $part = bccomp($left, $available, 6) < 0 ? $left : $available;
            if (bccomp($part, '0', 6) > 0) {
                $pool[$owner.'|'.$item] = bcsub($available, $part, 6);
                $taken = bcadd($taken, $part, 6);
                $own = $own || $owner !== self::COMPANY;
            }
        }

        return ['taken' => $taken, 'own' => $own];
    }

    /**
     * @param  array<string,numeric-string>  $pool
     * @return ?numeric-string
     */
    public function estimate(EoraPostgresConnection $db, string $plant, string $item, string $date, array $pool, ?string $customer = null): ?string
    {
        $this->warnings = [];
        if ($this->recipe($db, $plant, $item, $date) === null) {
            return null;
        }
        $low = 0;
        $high = 1000000000;
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            $copy = $pool;
            if ($this->consume($db, $plant, $item, (string) $middle, $date, $copy, [], false, $customer)) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        return (string) $low;
    }

    /**
     * Makes `$qty` of the item from the pool. One production posting uses one material owner (D-135), so a customer's part
     * is made in whole runs: as much as the customer's own material makes on its own first (D-1), the rest from company
     * material only — where company material may serve that customer for every component (D-3).
     *
     * @param  array<string,numeric-string>  $pool
     * @param  list<string>  $path
     */
    public function consume(EoraPostgresConnection $db, string $plant, string $item, string $qty, string $date, array &$pool, array $path, bool $reserveShortages = false, ?string $customer = null): bool
    {
        $qty = MpsItemInput::num($qty);
        // the runs planned before for the other side of its pair already made some of it (D-164 R-6)
        if ($this->recipe($db, $plant, $item, $date) !== null && isset($this->pairedOutputs[$plant.'|'.$item.'|'.$date])) {
            $qty = bcsub($qty, $this->take($pool, $customer, $item, $qty)['taken'], 6);
            if (bccomp($qty, '0', 6) <= 0) {
                return true;
            }
        }
        if ($customer === null) {
            return $this->consumeAs($db, $plant, $item, $qty, $date, $pool, $path, $reserveShortages, self::COMPANY, null);
        }
        $low = 0;
        $high = (int) bcdiv($qty, '1', 0);
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            $copy = $pool;
            if ($this->consumeAs($db, $plant, $item, (string) $middle, $date, $copy, $path, false, $customer, $customer)) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }
        if ($low > 0) {
            $this->consumeAs($db, $plant, $item, (string) $low, $date, $pool, $path, false, $customer, $customer);
        }
        $rest = bcsub($qty, (string) $low, 6);
        if (bccomp($rest, '0', 6) <= 0) {
            return true;
        }
        if (! $reserveShortages) {
            return $this->consumeAs($db, $plant, $item, $rest, $date, $pool, $path, false, self::COMPANY, $customer);
        }
        // a draft keeps what it needs committed even when short: a company run where company material may serve every
        // component, holding what company stock there is; otherwise the rest stays the customer's run and holds whatever
        // of the customer's own material is left for it
        $recipe = $this->recipe($db, $plant, $item, $date) ?? [];
        $company = true;
        foreach ($recipe as $line) {
            $company = $company && $this->companyServes($customer, $line['item']);
        }

        return $this->consumeAs($db, $plant, $item, $rest, $date, $pool, $path, true, $company ? self::COMPANY : $customer, $customer);
    }

    /**
     * One owner's run: every component (and Semi-Finished made on the way) from that owner's material only.
     *
     * @param  array<string,numeric-string>  $pool
     * @param  list<string>  $path
     * @param  numeric-string  $qty
     */
    private function consumeAs(EoraPostgresConnection $db, string $plant, string $item, string $qty, string $date, array &$pool, array $path, bool $reserveShortages, string $owner, ?string $customer): bool
    {
        if (in_array($item, $path, true) || count($path) >= 20) {
            $this->warnings['BOM_CYCLE_OR_DEPTH'] = true;

            return false;
        }
        $recipe = $this->recipe($db, $plant, $item, $date);
        if ($recipe === null) {
            return false;
        }
        $covered = true;
        $stages = $this->stages($db, $plant, $item, $date);
        if ($stages !== []) {
            // the pieces of a process are the material they were made from: whose they are decides like for that (D-141 D-3)
            $serves = $owner !== self::COMPANY || array_filter($recipe, fn (array $l): bool => ! $this->companyServes($customer, $l['item'])) === [];
            $recipe = [];
            foreach (StagePlan::of($qty, $stages, $pool, $serves ? [$owner] : []) as $i => $plan) {
                foreach ($stages[$i]['lines'] as $n => $l) {
                    $need = $l['itemType'] === 'SCRAP' ? '0' : $this->conversions->toBase($db, $l['item'], $l['uom'], $l['baseUom'], $plan['needs'][$n]['qty'], $date);
                    if ($need === null) {
                        $this->warnings['UOM_CONVERSION_MISSING'] = true;

                        return false;
                    }
                    $recipe[] = ['item' => $l['item'], 'type' => $l['itemType'], 'per' => $need, 'denominator' => null, 'decimals' => $l['decimals'], 'need' => $need];
                }
                // what whole sheets make too much is there for the next need of this part
                if ($stages[$i]['output'] !== null && bccomp($plan['surplus'], '0', 6) > 0) {
                    $key = $owner.'|'.$stages[$i]['output'];
                    $pool[$key] = bcadd($pool[$key] ?? '0', $plan['surplus'], 6);
                }
            }
        }
        foreach ($recipe as $line) {
            // paired: whole cycles of the quantity (per side) × material per cycle (one sheet, or the KG of one coil stroke)
            $need = isset($line['need']) ? $line['need'] : ($line['denominator'] === null ? bcmul($qty, MpsItemInput::num($line['per']), 6)
                : bcmul(RecoveryCalculation::ceil(bcdiv($qty, MpsItemInput::num($line['denominator']), 6)), MpsItemInput::num($line['per']), 6));
            // a paired line is already whole cycles × material per cycle, exactly what its work order needs; others round up
            // to what the unit can issue
            if ($line['denominator'] === null) {
                $scale = bcpow('10', (string) $line['decimals'], 0);
                $scaled = bcmul($need, $scale, 6);
                $rounded = bcdiv($scaled, '1', 0);
                if (bccomp($scaled, $rounded, 6) > 0) {
                    $rounded = bcadd($rounded, '1', 0);
                }
                $need = bcdiv($rounded, $scale, 6);
            }
            // company material serves a customer's run only where it may (D-3)
            $key = $owner.'|'.$line['item'];
            $available = $owner === self::COMPANY && ! $this->companyServes($customer, $line['item']) ? '0' : MpsItemInput::num($pool[$key] ?? '0');
            $take = bccomp($need, $available, 6) < 0 ? $need : $available;
            if (bccomp($take, '0', 6) > 0) {
                $pool[$key] = bcsub($available, $take, 6);
            }
            $remaining = bcsub($need, $take, 6);
            if (bccomp($remaining, '0', 6) > 0 && ($line['type'] !== 'SEMI_FINISHED'
                || ! $this->consumeAs($db, $plant, $line['item'], $remaining, $date, $pool, [...$path, $item], $reserveShortages, $owner, $customer))) {
                if (! $reserveShortages) {
                    return false;
                }
                // A draft still needs the other components when this one is short.
                $covered = false;
            }
        }
        if (! $covered) {
            return false;
        }

        $pair = $this->pairedOutputs[$plant.'|'.$item.'|'.$date] ?? null;
        if ($pair !== null) {
            $sheets = bcdiv($qty, $pair['yield'], 0);
            if (bccomp(bcmul($sheets, $pair['yield'], 0), $qty, 6) < 0) {
                $sheets = bcadd($sheets, '1', 0);
            }
            $produced = bcmul($sheets, $pair['yield'], 0);
            // the run's owner owns its output, paired surplus included
            $pool[$owner.'|'.$item] = bcadd($pool[$owner.'|'.$item] ?? '0', bcsub($produced, $qty, 6), 6);
            $pool[$owner.'|'.$pair['other']] = bcadd($pool[$owner.'|'.$pair['other']] ?? '0', $produced, 6);
        }

        return true;
    }

    /** @return list<RecipeStage> */
    private function stages(EoraPostgresConnection $db, string $plant, string $item, string $date): array
    {
        return $this->stages[$plant.'|'.$item.'|'.$date] ??= StageItems::enabled() ? StageRecipe::inForce($db, $plant, $item, $date) : [];
    }

    /**
     * What the processes and whole sheets of these parts are planned from, for the fingerprint of a saved plan; empty for parts
     * planned from their BOM alone, so plans without such parts stay as they are.
     *
     * @param  list<string>  $items
     * @return list<array<string, list<RecipeStage>>>
     */
    public function stageInputs(EoraPostgresConnection $db, string $plant, array $items, string $date): array
    {
        sort($items);
        $out = [];
        foreach ($items as $item) {
            $stages = $this->stages($db, $plant, $item, $date);
            if (count($stages) > 1 || array_filter($stages[0]['lines'] ?? [], static fn (array $l): bool => $l['sheet']) !== []) {
                $out[$item] = $stages;
            }
        }

        return $out === [] ? [] : [$out];
    }

    /** @return ?array<int,array{item:string,type:string,per:string,denominator:?string,decimals:int}> */
    private function recipe(EoraPostgresConnection $db, string $plant, string $item, string $date): ?array
    {
        $key = $plant.'|'.$item.'|'.$date;
        if (array_key_exists($key, $this->recipes)) {
            return $this->recipes[$key];
        }
        $pair = $db->selectOne("select r.item_id, v.paired_item_id, v.pairs_per_sheet from routings r join routing_versions v on v.routing_id = r.id
            where r.plant_id = ? and r.routing_kind = 'PRIMARY' and r.status = 'ACTIVE'
              and ?::uuid in (r.item_id,v.paired_item_id) and v.paired_item_id is not null
              and v.status in ('APPROVED','SUPERSEDED') and v.effective_from <= ?::date and (v.effective_to is null or v.effective_to >= ?::date)
            order by v.effective_from desc limit 1", [$plant, $item, $date, $date]);
        if ($pair !== null) {
            $this->pairedOutputs[$key] = ['other' => (string) ($pair->item_id === $item ? $pair->paired_item_id : $pair->item_id), 'yield' => MpsItemInput::num($pair->pairs_per_sheet)];
        }
        $bom = $db->selectOne("select id from bom_versions where item_id = ? and status in ('APPROVED','SUPERSEDED')
            and effective_from <= ?::date and (effective_to is null or effective_to >= ?::date) order by effective_from desc limit 1", [$pair->item_id ?? $item, $date, $date]);
        if ($bom === null) {
            $this->warnings['NO_APPROVED_BOM'] = true;

            return $this->recipes[$key] = null;
        }
        $lines = [];
        foreach ($db->select("select l.component_item_id, l.gross_qty_per::text as per, l.uom_id, i.base_uom_id, i.item_type, u.decimals, u.code as base_uom
             from bom_lines l join items i on i.id = l.component_item_id join uoms u on u.id = i.base_uom_id
             where l.bom_version_id = ? and i.item_type <> 'SCRAP' order by l.line_no", [$bom->id]) as $line) {
            // a paired output (D-132, D-164) runs from one raw material: whole sheets, or coil strokes of KG per stroke
            if ($pair !== null && ($line->item_type !== 'RAW' || ! in_array($line->base_uom, ['SHEET', 'KG'], true) || $lines !== [])) {
                $this->warnings['PAIRED_BOM_INVALID'] = true;

                return $this->recipes[$key] = null;
            }
            $per = $this->conversions->toBase($db, (string) $line->component_item_id, (string) $line->uom_id, (string) $line->base_uom_id, MpsItemInput::num($line->per), $date);
            if ($per === null) {
                $this->warnings['UOM_CONVERSION_MISSING'] = true;

                return $this->recipes[$key] = null;
            }
            $lines[] = ['item' => (string) $line->component_item_id, 'type' => (string) $line->item_type, 'per' => $pair !== null && $line->base_uom === 'SHEET' ? '1' : $per,
                'denominator' => $pair === null ? null : (string) $pair->pairs_per_sheet, 'decimals' => (int) $line->decimals];
        }
        if ($lines === []) {
            $this->warnings['NO_APPROVED_BOM'] = true;
        }

        return $this->recipes[$key] = ($lines === [] ? null : $lines);
    }
}
