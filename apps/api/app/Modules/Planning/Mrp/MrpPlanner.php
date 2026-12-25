<?php

declare(strict_types=1);

namespace App\Modules\Planning\Mrp;

use App\Modules\Planning\Mps\MpsEngine;
use App\Modules\Planning\Mps\MpsInputs;
use App\Modules\Planning\Mps\MpsItemInput;
use App\Modules\Planning\Mps\WorkingDays;
use App\Modules\Planning\Recovery\MaterialCapacity;
use App\Modules\Planning\Routing\PairedOutputs;
use App\Modules\Planning\Routing\StageItems;
use App\Modules\Planning\Routing\StageLeftovers;
use App\Modules\Planning\Routing\StagePlan;
use App\Modules\Planning\Routing\StageRecipe;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use DateTimeImmutable;
use stdClass;

/**
 * Basic MRP of one run (doc 34 §1.4, D-124, D-059, BR-PLN-06), written into the run's rows as it goes:
 * - level 0: the planned orders of the approved MPS (finished goods, already netted by the MPS);
 * - each order is exploded through the BOM version in force on its start date: per line, order qty × gross quantity per
 *   piece (scrap allowance already in it, applied once, #68), converted to the component's base unit, due on the order's
 *   start date;
 * - components are planned by low-level code (deepest use), each with the MPS netting (MpsEngine: day by day, lot-for-lot
 *   per week, lead time in working days): semi-finished (MAKE) → planned child work orders, exploded in turn; raw
 *   material / consumable (BUY) → the shortage list, need date and order-by date = need − purchase lead time;
 * - supply: on hand UNRESTRICTED at the plant (not at production, staging, in transit or virtual) minus what released
 *   work orders still need of it (committed; a WO released from the plan and still Draft through the BOM in force), plus
 *   supplier inbound (open, on its expected date) and the remaining output of released work orders and of WOs from the
 *   plan (on their due date, D-125); safety stock per item + plant.
 * An item the MPS plans keeps its MPS orders; dependent demand on it is netted against the MPS's own position.
 *
 * Owners (doc 39 slice 4, D-141, D-156): stock and supply carry their owner (lot owner, inbound owner, a work order's
 * production customer; else the company), a requirement the customer its parent is made for. A customer's need takes its
 * own stock first (D-1), then company stock unless it supplies that material itself and may not be topped up (D-3). An
 * order is split per customer that supplies a material of the item's BOM (its work order must be able to take that
 * customer's material, D-135): the MPS's orders by their pegs, MRP's by the demand they cover; the rest is one company
 * order. A raw-material shortage of a customer without top-up is "customer to supply" (`customer_id` on the BUY line),
 * everything else "company to buy". Without customer material everything is company and the plan is the aggregate one.
 *
 * Two items made by one operation share its orders (D-132, D-164): MRP nets both sides into orders on the item that has the
 * routing, on top of the MPS's paired orders when the MPS plans them (finished pairs).
 *
 * @phpstan-import-type RecipeStage from StageRecipe
 * @phpstan-import-type Planned from StagePlan
 *
 * @phpstan-type MpsOrder array{mps: string, qty: numeric-string, due: string, start: string, week: string, warnings: list<string>, customers: array<string, numeric-string>, paired: bool}
 */
final class MrpPlanner
{
    private MpsInputs $live;

    public function __construct(private readonly MpsInputs $inputs) {}

    private const array OPEN_WO = ['RELEASED', 'IN_PROGRESS', 'ON_HOLD'];

    private const int MAX_LEVEL = 20;

    private string $runId;

    private string $plant;

    private string $today;

    private string $horizonStart;

    private int $weeks;

    private WorkingDays $days;

    /** @var array<string, string> item id => its mrp_items row id (written when the item is planned) */
    private array $rows = [];

    /** @var array<string, list<array{parent: string, line: string, date: string, qty: numeric-string, customer: ?string}>> item id => dependent demand not yet written */
    private array $pending = [];

    /** @var array<string, stdClass> Both item IDs point to the same effective paired routing. */
    private array $pairs = [];

    /** @var array<string, array<string, true>> item id => warnings found while reading its inputs */
    private array $itemWarnings = [];

    /** @var array<string, array<string, true>> customer => materials it supplies (D-4) */
    private array $supplied = [];

    /** @var array<string, bool> customer => company material may top it up (D-3) */
    private array $topUp = [];

    /** @var array<string, string> customer id => code (D-2 order) */
    private array $codes = [];

    /** @var array<string, list<string>> item id => its BOM components (every version that can be in force) */
    private array $children = [];

    /** @var array<string, bool> "customer|item" => the customer supplies a material somewhere in the item's BOM */
    private array $ownMaterial = [];

    /** @var array<string, numeric-string> "owner|item" => leftovers of a process nobody plans with yet (D-173 (3)) */
    private array $leftovers = [];

    /** @var array<string, array<string, ?numeric-string>> Draft from the plan => BOM line => what it needs in the base unit (null: no conversion) */
    private array $draftNeeds = [];

    /** @var array<string, list<RecipeStage>> item|date => its processes */
    private array $stages = [];

    /**
     * Plans the run from the planned orders of its MPS.
     */
    public function run(EoraPostgresConnection $db, string $runId, string $plant, string $mpsVersionId, string $today, string $horizonStart, int $weeks): void
    {
        [$this->runId, $this->plant, $this->today, $this->horizonStart, $this->weeks] = [$runId, $plant, $today, $horizonStart, $weeks];
        $end = (new DateTimeImmutable($horizonStart))->modify('+'.(7 * $weeks - 1).' days')->format('Y-m-d');
        $this->days = MpsInputs::workingDays($db, $plant, $horizonStart, $end);
        $this->live = $this->inputs->load($db, $plant, $horizonStart, $weeks);
        $this->reset();
        ['supplied' => $this->supplied, 'topUp' => $this->topUp] = MaterialCapacity::ownerRules($db);
        $this->codes = [];
        foreach ($db->select('select id, code from customers order by id') as $c) {
            $this->codes[(string) $c->id] = (string) $c->code;
        }
        $this->ownMaterial = [];
        $this->pairs = PairedOutputs::between($db, $plant, $today, $end);
        $this->loadLeftovers($db);

        // the MPS's items (with or without planned orders) and its planned orders
        $mps = [];
        foreach ($db->select('select id, item_id from mps_items where mps_version_id = ? order by item_id', [$mpsVersionId]) as $r) {
            $mps[(string) $r->item_id] = (string) $r->id;
        }
        // what each MPS order covers per customer (its pegs; safety stock and older MPS without customers: the company); an
        // order for two parts makes the same quantity of both, so per customer the larger side's
        $byOrder = [];
        foreach ($db->select(
            'select p.planned_order_id, d.customer_id, trim_scale(sum(p.qty))::text as qty from mps_pegs p left join mps_demands d on d.id = p.mps_demand_id
              where p.mps_version_id = ? and d.customer_id is not null group by p.planned_order_id, d.customer_id, d.mps_item_id order by 1, 2',
            [$mpsVersionId],
        ) as $p) {
            $covered = $byOrder[(string) $p->planned_order_id][(string) $p->customer_id] ?? '0';
            $byOrder[(string) $p->planned_order_id][(string) $p->customer_id] = bccomp(MpsItemInput::num($p->qty), $covered, 6) > 0 ? MpsItemInput::num($p->qty) : $covered;
        }
        $orders = [];
        foreach ($db->select(
            'select o.id, mi.item_id, trim_scale(o.qty)::text as qty, o.due_date::text as due, o.start_date::text as start, o.week_start::text as week, o.warnings::text as warnings, o.paired_routing_version_id as paired
               from mps_planned_orders o join mps_items mi on mi.id = o.mps_item_id where o.mps_version_id = ? order by mi.item_id, o.week_start',
            [$mpsVersionId],
        ) as $o) {
            $orders[(string) $o->item_id][] = ['mps' => (string) $o->id, 'qty' => MpsItemInput::num($o->qty), 'due' => (string) $o->due,
                'start' => (string) $o->start, 'week' => (string) $o->week, 'warnings' => self::list((string) $o->warnings), 'customers' => $byOrder[(string) $o->id] ?? [],
                'paired' => $o->paired !== null];
        }
        // materials with a safety stock are planned even without requirement (and, below, components of live work orders)
        $safety = array_map(static fn (stdClass $r) => (string) $r->item_id, $db->select(
            "select p.item_id from item_plan_parameters p join items i on i.id = p.item_id
              where p.plant_id = ? and p.safety_stock > 0 and i.status = 'ACTIVE' and i.item_type in ('SEMI_FINISHED', 'RAW', 'CONSUMABLE') order by p.item_id",
            [$plant],
        ));
        // components live work orders still need (material lines of released ones, the BOM of Drafts from the plan) are
        // planned even without new requirement: their need is committed against stock
        foreach ($db->select(
            "select distinct m.component_item_id as item_id from work_order_materials m join work_orders w on w.id = m.work_order_id
              where w.plant_id = ? and w.status in ('".implode("', '", self::OPEN_WO)."')
             union
             select distinct l.component_item_id from work_orders w
               join lateral (select v.id from bom_versions v where v.item_id = w.item_id and v.status in ('APPROVED', 'SUPERSEDED')
                               and v.effective_from <= ?::date and (v.effective_to is null or v.effective_to >= ?::date) order by v.effective_from desc limit 1) b on true
               join bom_lines l on l.bom_version_id = b.id join items i on i.id = l.component_item_id
              where w.plant_id = ? and w.status in ('DRAFT', 'SUBMITTED') and (w.mrp_order_id is not null or exists (select 1 from daily_recovery_plans dp where dp.work_order_id = w.id)) and i.item_type <> 'SCRAP'",
            [$plant, $today, $today, $plant],
        ) as $r) {
            $safety[] = (string) $r->item_id;
        }
        // a part whose work order misses its leftovers is shown, also without anything else to plan for it
        array_push($safety, ...array_map(strval(...), array_keys($this->itemWarnings)));
        $safety = array_values(array_unique($safety));
        // every item once, by low-level code: all its parents are exploded before it is netted
        $levels = $this->levels($db, array_values(array_unique([...array_keys($mps), ...$safety])));
        foreach ($safety as $item) {
            $levels[$item] ??= 1;
        }
        foreach ($this->pairs as $pair) {
            $main = (string) $pair->item_id;
            $other = (string) $pair->paired_item_id;
            if (isset($levels[$main]) || isset($levels[$other])) {
                $levels[$main] = $levels[$other] = max($levels[$main] ?? 0, $levels[$other] ?? 0);
            }
        }
        $byLevel = [];
        foreach ($levels as $item => $level) {
            $byLevel[$level][] = (string) $item;
        }
        ksort($byLevel);
        $safetySet = array_flip($safety);
        foreach ($byLevel as $level => $items) {
            sort($items);
            foreach ($items as $item) {
                if (isset($this->pairs[$item])) {
                    $pair = $this->pairs[$item];
                    $primary = (string) $pair->item_id;
                    $other = (string) $pair->paired_item_id;
                    if ($item !== $primary) {
                        continue; // planned with its pair
                    }
                    if (isset($mps[$primary]) || isset($mps[$other])) {
                        $this->planMpsPair($db, $pair, $level, $orders);
                    } elseif (isset($this->pending[$primary]) || isset($this->pending[$other])
                        || isset($safetySet[$primary]) || isset($safetySet[$other])) {
                        $this->planPair($db, $pair, $level);
                    }
                } elseif (isset($mps[$item])) {
                    $this->planMpsItem($db, $item, $level, $orders[$item] ?? []);
                } elseif (isset($this->pending[$item]) || isset($safetySet[$item])) {
                    $this->plan($db, $item, $level);
                }
            }
        }
        // a component outside the BOM graph (not expected: the graph is a superset of the BOMs used), and its descendants
        for ($guard = 0; $this->pending !== [] && $guard < 1000; $guard++) {
            $item = (string) array_key_first($this->pending);
            $this->plan($db, $item, self::MAX_LEVEL, isset($this->rows[$item]));
        }
    }

    /**
     * An item of the MPS: its MPS planned orders are written (and exploded) as approved, split per customer that supplies a
     * material of it; dependent demand on it is netted together with its independent demand against its live position and
     * the MPS orders not yet released (as supply), so stock its independent demand uses is never counted twice; what is
     * still short becomes MRP orders on top.
     *
     * @param  list<MpsOrder>  $orders
     */
    private function planMpsItem(EoraPostgresConnection $db, string $item, int $level, array $orders): void
    {
        $kind = $this->kindOf($db, $item);
        $in = $this->mpsPosition($db, $item, $kind);
        $drafts = $in->demands; // what Drafts from the plan need of it (dated)
        $row = $this->insertItem($db, $item, $kind, $level, $in);
        $unreleased = [];
        foreach ($orders as $o) {
            array_push($unreleased, ...$this->writeMpsOrder($db, $item, $o));
        }
        if (! isset($this->pending[$item]) && $drafts === []) {
            return;
        }
        $this->addMpsPlan($in, $unreleased);
        $this->netDependent($db, $item, $kind, $row, $in, false);
    }

    /**
     * Two parts the MPS plans together (finished pairs, D-164 R-6): its planned orders are written as approved, each making
     * both parts; what work orders and other items need of either part on top of the MPS is netted for both together.
     *
     * @param  array<string, list<MpsOrder>>  $orders  item id => its MPS planned orders
     */
    private function planMpsPair(EoraPostgresConnection $db, stdClass $pair, int $level, array $orders): void
    {
        $sides = [];
        foreach ([(string) $pair->item_id, (string) $pair->paired_item_id] as $item) {
            $sides[$item] = $this->mpsPosition($db, $item, 'MAKE');
            $this->insertItem($db, $item, 'MAKE', $level, $sides[$item]);
        }
        $dependent = false;
        foreach ($sides as $item => $in) {
            $dependent = $dependent || isset($this->pending[$item]) || $in->demands !== [];
        }
        $unreleased = array_fill_keys(array_keys($sides), []);
        foreach (array_keys($sides) as $item) {
            foreach ($orders[$item] ?? [] as $o) {
                $recipe = PairedOutputs::versionOn($pair, max($o['start'], $this->today));
                $supply = $this->writeMpsOrder($db, $item, $o, $recipe);
                foreach ($recipe === null ? [$item] : array_keys($sides) as $made) {
                    array_push($unreleased[$made], ...$supply);
                }
            }
        }
        if (! $dependent) {
            return;
        }
        foreach ($sides as $item => $in) {
            $this->addMpsPlan($in, $unreleased[$item]);
            $this->recordRequirements($db, $item, $this->rows[$item], $in);
        }
        $this->netPair($db, $pair, $sides);
    }

    /**
     * The item's position for what is needed on top of the MPS: its live position as the MPS reads it, plus what released
     * work orders still need of it; `demands` holds what Drafts from the plan need (the MPS's own demand: addMpsPlan).
     */
    private function mpsPosition(EoraPostgresConnection $db, string $item, string $kind): MpsItemInput
    {
        // the item's live position as the MPS reads it: stock per owner, allocations beyond the horizon, safety stock, its
        // independent demand (firm + net forecast, per customer) and supply (QC released, every live work order incl.
        // Drafts from the plan, per owner)
        $live = $this->live->items[$item] ?? null;
        $own = $this->input($db, $item, $kind);
        $in = new MpsItemInput($item, $live->uomId ?? $own->uomId);
        $in->onHand = $live->onHand ?? $own->onHand;
        $in->safetyStock = $live === null ? $own->safetyStock : $live->safetyStock;
        $in->leadTimeDays = $live === null ? $own->leadTimeDays : $live->leadTimeDays;
        $in->noTopUp = $own->noTopUp;
        // what released work orders still need of it (per owner), on top of the allocations beyond the horizon
        $in->outOfScope = bcadd($live->outOfScope ?? '0', $own->outOfScope, 6);
        $in->owners = $live === null ? $own->owners : $live->owners;
        if ($live !== null) {
            foreach ($own->owners as $owner => $position) {
                $in->owners[$owner] ??= ['onHand' => '0', 'outOfScope' => '0'];
                $in->owners[$owner]['outOfScope'] = bcadd($in->owners[$owner]['outOfScope'], $position['outOfScope'], 6);
            }
        }
        $in->demands = $own->demands;
        $in->supplies = $live === null ? $own->supplies : $live->supplies;

        return $in;
    }

    /**
     * Adds the MPS's own demand of the item and its orders not yet released (as supply) to the position.
     *
     * @param  list<array{key: string, kind: string, date: string, qty: numeric-string, owner: string}>  $unreleased
     */
    private function addMpsPlan(MpsItemInput $in, array $unreleased): void
    {
        foreach ($this->live->items[$in->itemId]->demands ?? [] as $d) {
            $in->demands[] = [...$d, 'key' => 'mps:'.$d['key']];
        }
        array_push($in->supplies, ...$unreleased);
    }

    /**
     * Writes an MPS planned order, split per customer that supplies a material of the item, and returns what of it is not
     * yet released (supply for needs on top of the MPS). With $pair each part is whole cycles of the paired routing.
     *
     * @param  MpsOrder  $o
     * @return list<array{key: string, kind: string, date: string, qty: numeric-string, owner: string}>
     */
    private function writeMpsOrder(EoraPostgresConnection $db, string $item, array $o, ?stdClass $pair = null): array
    {
        // what the order makes must still be what its work order will make: both parts or one, in whole cycles
        if ($o['paired'] !== ($pair !== null) || ($pair !== null && bccomp(bcmod($o['qty'], $pair->pairs_per_sheet, 6), '0', 6) !== 0)) {
            $code = (string) $db->selectOne('select code from items where id = ?', [$item])->code;
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Paired routing changed',
                "The paired routing of {$code} changed after this MPS was calculated. Calculate and approve the MPS again.");
        }
        $unreleased = [];
        $parts = $this->split($item, 'MAKE', $o['qty'], $o['customers'], $this->decimals($db, $item), $pair === null ? null : MpsItemInput::num($pair->pairs_per_sheet));
        foreach ($parts as $customer => $qty) {
            $customer = $customer === MpsEngine::COMPANY ? null : (string) $customer;
            // an MPS order (its part for this customer) already released to a live work order (from any run of this
            // MPS) is that work order now: its components count through the work order, it is not exploded again, and
            // it supplies as the work order (D-125). A whole (unsplit) order and any part of it exclude each other.
            $converted = $db->selectOne(
                "select 1 as ok from work_orders w join mrp_orders x on x.id = w.mrp_order_id
                  where w.status <> 'CANCELLED' and x.mps_planned_order_id = ? and (x.customer_id is not distinct from ?::uuid or x.qty >= ?::numeric or ?::numeric >= ?::numeric)",
                [$o['mps'], $customer, $o['qty'], $qty, $o['qty']],
            ) !== null;
            $this->makeOrder($db, $item, 'MPS', $o['mps'], $o['week'], $qty, $o['due'], $o['start'], $o['warnings'], ! $converted, $pair, $customer);
            if (! $converted) {
                $unreleased[] = ['key' => 'mps:'.$o['mps'].':'.($customer ?? MpsEngine::COMPANY), 'kind' => 'MPS', 'date' => $o['due'], 'qty' => $qty,
                    'owner' => $customer ?? MpsEngine::COMPANY];
            }
        }

        return $unreleased;
    }

    /**
     * An order's quantity per part: each customer that must be able to use its own material (MAKE: it supplies a material
     * of the item's BOM; BUY: it supplies this material and may not be topped up) gets what the order covers for it; the
     * rest (company demand, other customers, safety stock, rounding) is one company part.
     *
     * A work order counts in its unit's decimals ($decimals): each customer part is rounded up to them (the rounding the
     * order already carries), so no part is fractional and no rounding remainder becomes an order of its own.
     *
     * An order of a paired routing splits in whole cycles ($perCycle pieces of each side).
     *
     * @param  numeric-string  $qty
     * @param  array<string, numeric-string>  $covered  customer => what the order covers of that customer's demand
     * @param  ?numeric-string  $perCycle
     * @return array<string, numeric-string> `COMPANY` or a customer id => quantity (> 0), company first
     */
    private function split(string $item, string $kind, string $qty, array $covered, ?int $decimals = null, ?string $perCycle = null): array
    {
        $parts = [];
        $rest = $qty;
        ksort($covered);
        foreach ($covered as $customer => $part) {
            if (bccomp($part, '0', 6) > 0 && ($kind === 'MAKE' ? $this->usesOwnMaterial($customer, $item) : in_array($customer, $this->noTopUp($item), true))) {
                if ($decimals !== null) {
                    $down = bcadd($part, '0', $decimals);
                    $part = bccomp($down, $part, 6) < 0 ? bcadd($down, bcpow('10', (string) -$decimals, $decimals), 6) : bcadd($down, '0', 6);
                }
                $part = $perCycle === null ? $part : PairedOutputs::roundUp($part, $perCycle);
                $part = bccomp($part, $rest, 6) > 0 ? $rest : $part;
                if (bccomp($part, '0', 6) <= 0) {
                    break; // the larger parts of a pair already take the whole order
                }
                $parts[$customer] = $part;
                $rest = bcsub($rest, $part, 6);
            }
        }
        if (bccomp($rest, '0', 6) > 0) {
            $parts = [MpsEngine::COMPANY => $rest, ...$parts];
        }

        return $parts;
    }

    /** Whether the customer supplies a material somewhere in the item's BOM (its work order must take that material, D-135). */
    private function usesOwnMaterial(string $customer, string $item): bool
    {
        if (! isset($this->supplied[$customer])) {
            return false;
        }
        if (isset($this->ownMaterial[$customer.'|'.$item])) {
            return $this->ownMaterial[$customer.'|'.$item];
        }
        $seen = [];
        $stack = $this->children[$item] ?? [];
        $found = false;
        while (! $found && $stack !== []) {
            $component = (string) array_pop($stack);
            if (isset($seen[$component])) {
                continue;
            }
            $seen[$component] = true;
            $found = isset($this->supplied[$customer][$component]);
            array_push($stack, ...($this->children[$component] ?? []));
        }

        return $this->ownMaterial[$customer.'|'.$item] = $found;
    }

    /** @return list<string> customers that supply this material themselves and may not be topped up with company material (D-3) */
    private function noTopUp(string $item): array
    {
        $customers = [];
        foreach ($this->supplied as $customer => $materials) {
            if (isset($materials[$item]) && ! ($this->topUp[$customer] ?? false)) {
                $customers[] = (string) $customer;
            }
        }

        return $customers;
    }

    /**
     * Nets an item's dependent demand against its supply and writes its rows (MAKE orders exploded in turn). With
     * $dependentOnly (an item already in the run, e.g. planned by the MPS) its stock and supply already serve that plan:
     * the dependent demand is planned on top, from nothing.
     */
    private function plan(EoraPostgresConnection $db, string $item, int $level, bool $dependentOnly = false): void
    {
        $kind = $this->kindOf($db, $item);
        if ($dependentOnly && isset($this->rows[$item])) {
            $input = new MpsItemInput($item, (string) $db->selectOne('select base_uom_id from items where id = ?', [$item])->base_uom_id);
            $p = $db->selectOne('select production_lead_time_days as made, purchase_lead_time_days as bought from item_plan_parameters where plant_id = ? and item_id = ?', [$this->plant, $item]);
            $lead = $p === null ? null : ($kind === 'MAKE' ? $p->made : $p->bought);
            $input->leadTimeDays = $lead === null ? null : (int) $lead;
            $input->noTopUp = $this->noTopUp($item);
            $row = $this->rows[$item];
        } else {
            $input = $this->input($db, $item, $kind);
            $row = $this->insertItem($db, $item, $kind, $level, $input);
        }
        $this->netDependent($db, $item, $kind, $row, $input, true);
    }

    /**
     * Writes the item's pending requirements, nets them (with $input's own demand and supply) and writes the resulting
     * orders and pegs; MAKE orders are exploded in turn. $writeSupply: the input's supply is the run's own (not the MPS's).
     */
    private function netDependent(EoraPostgresConnection $db, string $item, string $kind, string $row, MpsItemInput $input, bool $writeSupply): void
    {
        $this->recordRequirements($db, $item, $row, $input);
        // a work order counts in its unit's decimals: MAKE shortages are covered in whole units (the rest carries on)
        $plan = (new MpsEngine($this->days))->plan($input->forEngine(), $this->horizonStart, $this->weeks, $this->today, $kind === 'MAKE' ? $this->decimals($db, $item) : null);
        foreach ($writeSupply ? $plan['supplies'] : [] as $s) {
            $this->insertSupply($db, $row, $s);
        }
        $customerOf = [];
        foreach ($input->demands as $d) {
            $customerOf[$d['key']] = $d['customer'] ?? null;
        }
        foreach ($plan['plannedOrders'] as $o) {
            $warnings = array_values(array_filter([$o['startDate'] < $this->today ? 'LATE_START' : null, $input->leadTimeDays === null ? 'LEAD_TIME_NOT_CONFIGURED' : null]));
            // the order per part: what it covers per customer, the rest the company's (pegs follow their part)
            $covered = [];
            foreach ($o['pegs'] as $p) {
                $customer = $p['demand'] === null ? null : ($customerOf[$p['demand']] ?? null);
                if ($customer !== null) {
                    $covered[$customer] = bcadd($covered[$customer] ?? '0', $p['qty'], 6);
                }
            }
            $parts = $this->split($item, $kind, $o['qty'], $covered, $kind === 'MAKE' ? $this->decimals($db, $item) : null);
            foreach ($parts as $part => $qty) {
                $customer = $part === MpsEngine::COMPANY ? null : (string) $part;
                $id = $kind === 'MAKE'
                    ? $this->makeOrder($db, $item, 'MRP', null, $o['weekStart'], $qty, $o['dueDate'], $o['startDate'], $warnings, true, null, $customer)
                    : $this->insertOrder($db, $item, 'BUY', 'MRP', null, $o['weekStart'], $qty, $o['dueDate'], $o['startDate'], null, $warnings, null, $customer);
                $this->recordPegs($db, $id, array_values(array_filter($o['pegs'], function (array $p) use ($customerOf, $parts, $part): bool {
                    $customer = $p['demand'] === null ? null : ($customerOf[$p['demand']] ?? null);

                    return ($customer !== null && isset($parts[$customer]) ? $customer : MpsEngine::COMPANY) === $part;
                })));
            }
        }
    }

    /** @param array{key: string, kind: string, date: string, qty: numeric-string, owner?: string} $s */
    private function insertSupply(EoraPostgresConnection $db, string $row, array $s): void
    {
        $owner = $s['owner'] ?? MpsEngine::COMPANY;
        $db->insert(
            'insert into mrp_supplies (tenant_id, mrp_run_id, mrp_item_id, kind, inbound_line_id, work_order_id, supply_date, qty, owner_customer_id)
             values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?, ?, ?, ?)',
            [$this->runId, $row, $s['kind'], $s['kind'] === 'INBOUND' ? $s['key'] : null, $s['kind'] === 'WORK_ORDER' ? $s['key'] : null, $s['date'], $s['qty'],
                $owner === MpsEngine::COMPANY ? null : $owner],
        );
    }

    private function recordRequirements(EoraPostgresConnection $db, string $item, string $row, MpsItemInput $input): void
    {
        foreach ($this->pending[$item] ?? [] as $d) {
            $req = (string) $db->selectOne(
                'insert into mrp_requirements (tenant_id, mrp_run_id, mrp_item_id, parent_order_id, bom_line_id, due_date, qty, customer_id)
                 values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?, ?, ?) returning id',
                [$this->runId, $row, $d['parent'], $d['line'], $d['date'], $d['qty'], $d['customer']],
            )->id;
            $input->demands[] = ['key' => $req, 'kind' => 'FIRM', 'date' => $d['date'], 'qty' => $d['qty'],
                'customer' => $d['customer'], 'customerCode' => $d['customer'] === null ? null : ($this->codes[$d['customer']] ?? null)];
        }
        unset($this->pending[$item]);
    }

    /** @param list<array{demand: ?string, qty: numeric-string}> $pegs */
    private function recordPegs(EoraPostgresConnection $db, string $id, array $pegs): void
    {
        foreach ($pegs as $p) {
            if ($p['demand'] !== null && (str_starts_with($p['demand'], 'mps:') || str_starts_with($p['demand'], 'wo:') || str_starts_with($p['demand'], 'rel:'))) {
                continue; // the MPS's own demand, or a (released) work order's need: pegged there, not to a requirement of this run
            }
            $db->insert(
                'insert into mrp_pegs (tenant_id, mrp_run_id, order_id, requirement_id, qty) values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?)',
                [$this->runId, $id, $p['demand'], $p['qty']],
            );
        }
    }

    /**
     * Two independently netted items share each planned order of their paired routing and its whole cycles (sheets, or coil
     * strokes, D-164): per week and part (a customer that supplies the material, else the company), the larger side's need,
     * rounded up to whole cycles.
     */
    private function planPair(EoraPostgresConnection $db, stdClass $pair, int $level): void
    {
        $primary = (string) $pair->item_id;
        $sides = [];
        foreach ([$primary, (string) $pair->paired_item_id] as $item) {
            $input = $this->input($db, $item, 'MAKE');
            $row = $this->insertItem($db, $item, 'MAKE', $level, $input);
            $this->recordRequirements($db, $item, $row, $input);
            foreach ($input->supplies as $s) {
                $this->insertSupply($db, $row, $s);
            }
            $sides[$item] = $input;
        }
        $this->netPair($db, $pair, $sides);
    }

    /**
     * Plans what both sides still need, netted each on its own, into shared orders of the paired routing.
     *
     * @param  array<string, MpsItemInput>  $sides  item id => its demand and supply, requirements recorded
     */
    private function netPair(EoraPostgresConnection $db, stdClass $pair, array $sides): void
    {
        $primary = (string) $pair->item_id;
        $engine = new MpsEngine($this->days);
        $lead = $sides[$primary]->leadTimeDays;
        for ($week = 0; $week < $this->weeks; $week++) {
            $weekStart = (new DateTimeImmutable($this->horizonStart))->modify("+{$week} weeks")->format('Y-m-d');
            $due = null;
            $need = []; // part => the larger side's quantity
            $pegs = []; // part => pegs of both sides
            $safety = '0';
            foreach ($sides as $input) {
                $customerOf = [];
                foreach ($input->demands as $d) {
                    $customerOf[$d['key']] = $d['customer'] ?? null;
                }
                $plan = $engine->plan($input->forEngine(), $this->horizonStart, $this->weeks, $this->today, 0);
                foreach ($plan['plannedOrders'] as $o) {
                    if ($o['weekStart'] !== $weekStart) {
                        continue;
                    }
                    $due = $due === null ? $o['dueDate'] : min($due, $o['dueDate']);
                    $covered = [];
                    foreach ($o['pegs'] as $peg) {
                        $customer = $peg['demand'] === null ? null : ($customerOf[$peg['demand']] ?? null);
                        if ($customer !== null) {
                            $covered[$customer] = bcadd($covered[$customer] ?? '0', $peg['qty'], 6);
                        }
                    }
                    $parts = $this->split($primary, 'MAKE', $o['qty'], $covered, 0);
                    foreach ($parts as $part => $qty) {
                        $need[$part] = bccomp($need[$part] ?? '0', $qty, 6) < 0 ? $qty : $need[$part];
                    }
                    foreach ($o['pegs'] as $peg) {
                        $customer = $peg['demand'] === null ? null : ($customerOf[$peg['demand']] ?? null);
                        if ($peg['demand'] === null) {
                            $safety = bccomp($safety, $peg['qty'], 6) < 0 ? $peg['qty'] : $safety;
                        } else {
                            $pegs[$customer !== null && isset($parts[$customer]) ? $customer : MpsEngine::COMPANY][] = $peg;
                        }
                    }
                }
            }
            if ($due === null) {
                continue;
            }
            $start = $this->days->back($due, $lead ?? 0);
            $effective = max($start, $this->today);
            $recipe = $db->selectOne(
                "select v.id, v.pairs_per_sheet from routings r join routing_versions v on v.routing_id = r.id
                  where r.plant_id = ? and r.item_id = ? and r.routing_kind = 'PRIMARY' and r.status = 'ACTIVE'
                    and v.paired_item_id = ? and v.status in ('APPROVED', 'SUPERSEDED')
                    and v.effective_from <= ?::date and (v.effective_to is null or v.effective_to >= ?::date)",
                [$this->plant, $primary, $pair->paired_item_id, $effective, $effective],
            );
            if ($recipe === null) {
                throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Paired routing is not in force', "Approve the paired routing in force on {$effective} before planning its output.");
            }
            $pieces = MpsItemInput::num((string) $recipe->pairs_per_sheet);
            $warnings = array_values(array_filter([$start < $this->today ? 'LATE_START' : null, $lead === null ? 'LEAD_TIME_NOT_CONFIGURED' : null]));
            ksort($need);
            foreach ($need as $part => $qty) {
                $customer = $part === MpsEngine::COMPANY ? null : (string) $part;
                $rounded = bcmul(bcdiv(bcadd($qty, bcsub($pieces, '1', 0), 0), $pieces, 0), $pieces, 0);
                $id = $this->makeOrder($db, $primary, 'MRP', null, $weekStart, $rounded, $due, $start, $warnings, true, $recipe, $customer);
                $partPegs = $pegs[$part] ?? [];
                if ($customer === null && bccomp($safety, '0', 6) > 0) {
                    $partPegs[] = ['demand' => null, 'qty' => $safety];
                }
                $this->recordPegs($db, $id, $partPegs);
                foreach ($sides as $input) {
                    $input->supplies[] = ['key' => $id, 'kind' => 'WORK_ORDER', 'date' => $due, 'qty' => $rounded, 'owner' => $customer ?? MpsEngine::COMPANY];
                }
            }
        }
    }

    /**
     * Writes a MAKE order with the BOM version in force on its start date and keeps its lines' requirements (order qty ×
     * gross quantity per piece, in the component's base unit, due on its start date) for the components' planning.
     *
     * @param  numeric-string  $qty
     * @param  list<string>  $warnings
     */
    private function makeOrder(EoraPostgresConnection $db, string $item, string $source, ?string $mps, string $week, string $qty, string $due, string $start, array $warnings, bool $explode = true, ?stdClass $pair = null, ?string $customer = null): string
    {
        // an order whose start has passed starts today: the BOM in force today
        $on = max($start, $this->today);
        $bom = $db->selectOne(
            "select id from bom_versions where item_id = ? and status in ('APPROVED', 'SUPERSEDED')
                and effective_from <= ?::date and (effective_to is null or effective_to >= ?::date) order by effective_from desc limit 1",
            [$item, $on, $on],
        );
        $lines = [];
        $stages = [];
        $plan = [];
        if ($bom === null) {
            if ($pair !== null) {
                throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Paired BOM missing', 'Approve the blanking BOM before running MRP.');
            }
            $warnings[] = 'NO_BOM';
        } else {
            $stages = $pair === null && $explode ? $this->stagesOn($db, $item, $on) : [];
            if ($stages !== []) {
                // its processes, with leftovers first and whole sheets (D-173, D-174)
                $plan = $this->planStages($stages, StagePlan::whole(MpsItemInput::num($qty), $stages), $customer); // as its work order will be made
                foreach ($this->stageNeeds($db, $stages, $plan, $on) as $line => [$component, $need]) {
                    if ($need === null) {
                        $warnings[] = 'UOM_CONVERSION_MISSING';
                    } elseif (bccomp($need, '0', 6) > 0) {
                        $lines[] = [$component, $line, $need];
                    }
                }
            }
            $components = $stages !== [] ? [] : $db->select(
                "select l.id, l.component_item_id, l.uom_id, trim_scale(l.gross_qty_per)::text as per, i.base_uom_id, i.item_type, u.code as unit
                   from bom_lines l join items i on i.id = l.component_item_id join uoms u on u.id = l.uom_id
                  where l.bom_version_id = ? and i.item_type <> 'SCRAP' order by l.line_no",
                [$bom->id],
            );
            if ($pair !== null && (count($components) !== 1 || ! in_array($components[0]->unit, ['SHEET', 'KG'], true)
                || $components[0]->item_type !== 'RAW' || $components[0]->uom_id !== $components[0]->base_uom_id)) {
                throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Invalid paired BOM', 'A paired output needs one raw material in its base unit SHEET or KG (coil).');
            }
            foreach ($components as $l) {
                // paired (D-132, D-164): whole cycles of the order — sheets, or coil strokes × KG per stroke
                $cycles = $pair === null ? null : bcdiv($qty, (string) $pair->pairs_per_sheet, 0);
                $required = match (true) {
                    $cycles === null => bcmul($qty, MpsItemInput::num($l->per), 6),
                    $l->unit === 'SHEET' => $cycles,
                    default => bcmul($cycles, MpsItemInput::num($l->per), 6),
                };
                $need = $this->toBase($db, (string) $l->component_item_id, (string) $l->uom_id, (string) $l->base_uom_id, $required, $on);
                if ($need === null) {
                    $warnings[] = 'UOM_CONVERSION_MISSING';
                } elseif (bccomp($need, '0', 6) > 0) {
                    $lines[] = [(string) $l->component_item_id, (string) $l->id, $need];
                }
            }
        }
        $id = $this->insertOrder($db, $item, 'MAKE', $source, $mps, $week, $qty, $due, $start, $bom === null ? null : (string) $bom->id, array_values(array_unique($warnings)), $pair?->id, $customer);
        foreach (count($stages) > 1 ? $plan : [] as $i => $p) {
            $db->insert('insert into mrp_order_stages (tenant_id, mrp_run_id, mrp_order_id, stage_no, output_item_id, planned_qty, from_stock_qty) values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?, ?)',
                [$this->runId, $id, $i + 1, str_starts_with($stages[$i]['output'] ?? '', 'new:') ? null : $stages[$i]['output'], $p['planned'],
                    array_reduce($p['fromStock'], static fn (string $t, string $q): string => bcadd(MpsItemInput::num($t), $q, 6), '0')]);
        }
        foreach ($explode ? $lines : [] as [$component, $line, $need]) {
            // a component is needed for the customer the order is made for (its child work order inherits it)
            $this->pending[$component][] = ['parent' => $id, 'line' => $line, 'date' => $start, 'qty' => $need, 'customer' => $customer];
        }

        return $id;
    }

    /**
     * The item's inputs, per owner: on hand (lot owner), committed to released work orders (their customer's stock first,
     * then the company's), inbound (its owner) / work order supply (its production customer), parameters, demand (Drafts
     * from the plan: their production customer).
     */
    private function input(EoraPostgresConnection $db, string $item, string $kind): MpsItemInput
    {
        $in = new MpsItemInput($item, (string) $db->selectOne('select base_uom_id from items where id = ?', [$item])->base_uom_id);
        $in->noTopUp = $this->noTopUp($item);
        $left = []; // owner => stock not yet committed
        foreach ($db->select(
            "select lt.owner_customer_id as owner, trim_scale(sum(b.qty))::text as q from stock_balances b join locations l on l.id = b.location_id
               left join lots lt on lt.id = b.lot_id
              where b.plant_id = ? and b.item_id = ? and b.stock_status = 'UNRESTRICTED'
                and l.location_type not in ('MAT_AT_PROD', 'STAGING', 'CUSTODY_TRANSIT') and l.location_type not like 'V\\_%'
              group by lt.owner_customer_id order by lt.owner_customer_id nulls first",
            [$this->plant, $item],
        ) as $b) {
            $owner = self::owner($b->owner);
            $in->addStock($owner, 'onHand', MpsItemInput::num($b->q));
            $left[$owner] = MpsItemInput::num($b->q);
        }
        // what released work orders still need of it: required (in the base unit) − issued to them
        $byOrder = [];
        foreach ($db->select(
            "select m.work_order_id, w.production_customer_id as customer, m.uom_id, trim_scale(m.required_qty)::text as required, i.base_uom_id, coalesce(w.released_at::date, w.created_at::date)::text as released,
                    coalesce((select sum(g.qty_signed) from inventory_movements g join locations gl on gl.id = g.location_id and gl.location_type = 'MAT_AT_PROD'
                               where g.wo_id = m.work_order_id and g.item_id = m.component_item_id and g.movement_code in ('ISSUE_TO_PROD', 'RETURN_FROM_PROD')), 0) as issued
               from work_order_materials m join work_orders w on w.id = m.work_order_id join items i on i.id = m.component_item_id
              where w.plant_id = ? and m.component_item_id = ? and w.status in ('".implode("', '", self::OPEN_WO)."')",
            [$this->plant, $item],
        ) as $m) {
            // a component on several lines of one work order: its lines add up, what was issued to it (net of returns) once
            $wo = (string) $m->work_order_id;
            // the conversion the work order was released with (else the latest one); none: not netted, said on the item
            $required = $this->toBase($db, $item, (string) $m->uom_id, (string) $m->base_uom_id, MpsItemInput::num($m->required), (string) $m->released)
                ?? $this->toBase($db, $item, (string) $m->uom_id, (string) $m->base_uom_id, MpsItemInput::num($m->required), null);
            if ($required === null) {
                $this->itemWarnings[$item]['UOM_CONVERSION_MISSING'] = true;

                continue;
            }
            $byOrder[$wo] = [bcadd($byOrder[$wo][0] ?? '0', $required, 6), MpsItemInput::num($m->issued), self::owner($m->customer)];
        }
        // work orders released from the plan, still Draft / Waiting for release, have no material lines yet: they need their
        // components through the BOM in force (the one their release will take), on their current start (D-125)
        foreach ($db->select(
            "select w.id, l.id as line, w.production_customer_id as customer, trim_scale(case when rv.pairs_per_sheet is null then w.qty * l.gross_qty_per
                                       when (select u.code from uoms u where u.id = l.uom_id) = 'SHEET' then w.qty / rv.pairs_per_sheet
                                       else w.qty / rv.pairs_per_sheet * l.gross_qty_per end)::text as need, l.uom_id, i.base_uom_id, w.due_date::text as due,
                    (select p.production_lead_time_days from item_plan_parameters p where p.plant_id = w.plant_id and p.item_id = w.item_id) as lead
               from work_orders w
               join lateral (select v.id from bom_versions v where v.item_id = w.item_id and v.status in ('APPROVED', 'SUPERSEDED')
                               and v.effective_from <= ?::date and (v.effective_to is null or v.effective_to >= ?::date) order by v.effective_from desc limit 1) b on true
               join bom_lines l on l.bom_version_id = b.id and l.component_item_id = ?
               join items i on i.id = l.component_item_id
               left join mrp_orders mo on mo.id = w.mrp_order_id
               -- the pair the release will take: planned with the order, else the paired routing in force (a Daily Recovery Draft)
               left join lateral (select v.id from routings r2 join routing_versions v on v.routing_id = r2.id
                                    where r2.plant_id = w.plant_id and r2.item_id = w.item_id and r2.routing_kind = 'PRIMARY' and r2.status = 'ACTIVE'
                                      and v.paired_item_id is not null and v.status in ('APPROVED', 'SUPERSEDED')
                                      and v.effective_from <= ?::date and (v.effective_to is null or v.effective_to >= ?::date)
                                    order by v.effective_from desc limit 1) pr on true
               left join routing_versions rv on rv.id = coalesce(mo.paired_routing_version_id, pr.id)
              where w.plant_id = ? and w.status in ('DRAFT', 'SUBMITTED')
                and (w.mrp_order_id is not null or exists (select 1 from daily_recovery_plans dp where dp.work_order_id = w.id))",
            [$this->today, $this->today, $item, $this->today, $this->today, $this->plant],
        ) as $d) {
            $need = isset($this->draftNeeds[(string) $d->id]) ? ($this->draftNeeds[(string) $d->id][(string) $d->line] ?? null)
                : $this->toBase($db, $item, (string) $d->uom_id, (string) $d->base_uom_id, MpsItemInput::num($d->need), $this->today);
            if ($need === null) {
                $this->itemWarnings[$item]['UOM_CONVERSION_MISSING'] = true;

                continue;
            }
            if (bccomp($need, '0', 6) <= 0) {
                continue; // leftovers of the process cover it
            }
            // needed on the Draft's start as it stands now (its due date − the item's production lead time), so dated supply
            // (a child work order, inbound) by then covers it and a rescheduled Draft moves its needs
            $start = $this->days->back((string) $d->due, $d->lead === null ? 0 : (int) $d->lead);
            $customer = $d->customer === null ? null : (string) $d->customer;
            $in->demands[] = ['key' => 'wo:'.$d->id.':'.count($in->demands), 'kind' => 'FIRM', 'date' => $start, 'qty' => $need,
                'customer' => $customer, 'customerCode' => $customer === null ? null : ($this->codes[$customer] ?? null)];
        }
        // a work order of a customer takes that customer's stock first (D-1); the rest is the company's, unless company
        // material may not top that customer up (D-3): then it is the customer's still to supply, needed today
        ksort($byOrder);
        foreach ($byOrder as $wo => [$required, $issued, $owner]) {
            $open = bcsub($required, $issued, 6);
            if (bccomp($open, '0', 6) <= 0) {
                continue;
            }
            if ($owner !== MpsEngine::COMPANY) {
                $available = $left[$owner] ?? '0';
                $own = bccomp($available, $open, 6) < 0 ? $available : $open;
                if (bccomp($own, '0', 6) > 0) {
                    $in->addStock($owner, 'outOfScope', $own);
                    $left[$owner] = bcsub($available, $own, 6);
                    $open = bcsub($open, $own, 6);
                }
            }
            if (bccomp($open, '0', 6) > 0 && in_array($owner, $in->noTopUp, true)) {
                $in->demands[] = ['key' => 'rel:'.$wo, 'kind' => 'FIRM', 'date' => $this->today, 'qty' => $open,
                    'customer' => $owner, 'customerCode' => $this->codes[$owner] ?? null];
            } elseif (bccomp($open, '0', 6) > 0) {
                $in->addStock(MpsEngine::COMPANY, 'outOfScope', $open);
            }
        }
        foreach ($db->select(
            "select l.id, l.owner_customer_id as owner, l.expected_date::text as d, trim_scale(l.qty - coalesce((select sum(m.qty_signed) from inbound_receipts r
                      join inventory_documents d on d.id = r.document_id and d.status = 'POSTED'
                      join inventory_movements m on m.document_id = d.id and m.qty_signed > 0 where r.inbound_line_id = l.id), 0))::text as q
               from supplier_inbound_lines l where l.plant_id = ? and l.item_id = ? and l.cancelled_at is null order by l.id",
            [$this->plant, $item],
        ) as $r) {
            if (bccomp(MpsItemInput::num($r->q), '0', 6) > 0) {
                $in->supplies[] = ['key' => (string) $r->id, 'kind' => 'INBOUND', 'date' => (string) $r->d, 'qty' => MpsItemInput::num($r->q), 'owner' => self::owner($r->owner)];
            }
        }
        foreach ($db->select(
            // what a pair makes from company material serves every customer, as in the MPS and Daily Recovery (D-164 R-6)
            'select w.id, case when pv.paired_item_id is null or '.PairedOutputs::ownMaterial('w.production_customer_id').' then w.production_customer_id end as owner,
                    w.due_date::text as due, trim_scale(w.qty - g.good)::text as q
               from work_orders w '.PairedOutputs::OF_WORK_ORDER."
               cross join lateral (select coalesce(sum(m.qty_signed), 0) as good from inventory_movements m
                                     join inventory_documents d on d.id = m.document_id and d.doc_type = 'PRODUCTION_POSTING' and d.status = 'POSTED'
                                     join production_runs r on r.id = d.source_id
                                    where r.work_order_id = w.id and m.item_id = ? and m.movement_code = 'OUTPUT_GOOD' and m.qty_signed > 0) g
              where w.plant_id = ? and (w.item_id = ? or pv.paired_item_id = ?) and (w.status in ('".implode("', '", self::OPEN_WO)."') or (w.status in ('DRAFT', 'SUBMITTED') and (w.mrp_order_id is not null or exists (select 1 from daily_recovery_plans dp where dp.work_order_id = w.id))))
                and w.qty > g.good order by w.id",
            [$this->today, $this->today, $item, $this->plant, $item, $item],
        ) as $w) {
            $in->supplies[] = ['key' => (string) $w->id, 'kind' => 'WORK_ORDER', 'date' => (string) $w->due, 'qty' => MpsItemInput::num($w->q), 'owner' => self::owner($w->owner)];
        }
        $p = $db->selectOne('select trim_scale(safety_stock)::text as ss, production_lead_time_days as made, purchase_lead_time_days as bought from item_plan_parameters where plant_id = ? and item_id = ?',
            [$this->plant, $item]);
        if ($p !== null) {
            $in->safetyStock = $p->ss === null ? null : MpsItemInput::num($p->ss);
            $lead = $kind === 'MAKE' ? $p->made : $p->bought;
            $in->leadTimeDays = $lead === null ? null : (int) $lead;
        }

        return $in;
    }

    /**
     * The quantity in the item's base unit: as is, or through the item's unit conversion in force on $date (null: the latest).
     *
     * @param  numeric-string  $qty
     * @return ?numeric-string null when no conversion exists
     */
    public function toBase(EoraPostgresConnection $db, string $item, string $uom, string $base, string $qty, ?string $date): ?string
    {
        if ($uom === $base) {
            return $qty;
        }
        $c = $db->selectOne(
            'select trim_scale(factor)::text as f, from_uom_id = ? as forward from uom_conversions
              where item_id = ? and ((from_uom_id = ? and to_uom_id = ?) or (from_uom_id = ? and to_uom_id = ?))
                and (?::date is null or (effective_from <= ?::date and (effective_to is null or effective_to >= ?::date))) order by effective_from desc limit 1',
            [$uom, $item, $uom, $base, $base, $uom, $date, $date, $date],
        );
        if ($c === null) {
            return null;
        }

        return (bool) $c->forward ? bcmul($qty, MpsItemInput::num($c->f), 6) : bcdiv($qty, MpsItemInput::num($c->f), 6);
    }

    /**
     * Low-level codes: 0 for the MPS items, then the deepest use of each component through the BOM versions that can be in
     * force in the horizon (approved or superseded, not ended before it).
     *
     * @param  list<string>  $roots
     * @return array<string, int>
     */
    private function levels(EoraPostgresConnection $db, array $roots): array
    {
        $children = [];
        foreach ($db->select(
            "select distinct v.item_id, l.component_item_id from bom_versions v join bom_lines l on l.bom_version_id = v.id join items i on i.id = l.component_item_id
              where v.status in ('APPROVED', 'SUPERSEDED') and (v.effective_to is null or v.effective_to >= ?::date - 730) and i.item_type <> 'SCRAP'",
            [$this->horizonStart],
        ) as $e) {
            $children[(string) $e->item_id][] = (string) $e->component_item_id;
        }
        foreach ($this->pairs as $pair) {
            $main = (string) $pair->item_id;
            $other = (string) $pair->paired_item_id;
            $children[$main] = $children[$other] = array_values(array_unique([...($children[$main] ?? []), ...($children[$other] ?? [])]));
        }
        $this->children = $children;
        $level = array_fill_keys($roots, 0);
        $frontier = $roots;
        for ($depth = 1; $frontier !== [] && $depth <= self::MAX_LEVEL; $depth++) {
            $next = [];
            foreach ($frontier as $parent) {
                foreach ($children[$parent] ?? [] as $child) {
                    if (($level[$child] ?? -1) < $depth) {
                        $level[$child] = $depth;
                        $next[$child] = true;
                    }
                }
            }
            $frontier = array_keys($next);
        }

        return $level;
    }

    /**
     * The leftovers of the plant and what the Drafts already released from the plan will take of them, earliest first: they are
     * released before anything this run plans.
     */
    private function loadLeftovers(EoraPostgresConnection $db): void
    {
        $this->leftovers = $this->draftNeeds = $this->stages = [];
        if (! StageItems::enabled()) {
            return;
        }
        [$this->leftovers, $missing] = StageLeftovers::all($db, $this->plant);
        foreach ($missing as $m) {
            $this->itemWarnings[$m['part']]['LEFTOVER_MISSING'] = true;
        }
        foreach ($db->select(
            "select w.id, w.item_id, trim_scale(w.qty)::text as qty, w.production_customer_id as customer from work_orders w
              where w.plant_id = ? and w.status in ('DRAFT', 'SUBMITTED')
                and (w.mrp_order_id is not null or exists (select 1 from daily_recovery_plans dp where dp.work_order_id = w.id)) order by w.due_date, w.id",
            [$this->plant],
        ) as $w) {
            $stages = $this->stagesOn($db, (string) $w->item_id, $this->today);
            if ($stages !== []) {
                $plan = $this->planStages($stages, MpsItemInput::num($w->qty), $w->customer === null ? null : (string) $w->customer);
                $this->draftNeeds[(string) $w->id] = array_map(static fn (array $n): ?string => $n[1], $this->stageNeeds($db, $stages, $plan, $this->today));
            }
        }
    }

    /** @return list<RecipeStage> */
    private function stagesOn(EoraPostgresConnection $db, string $item, string $date): array
    {
        return $this->stages["{$item}|{$date}"] ??= StageItems::enabled() ? StageRecipe::inForce($db, $this->plant, $item, $date) : [];
    }

    /**
     * @param  list<RecipeStage>  $stages
     * @param  numeric-string  $qty
     * @return list<Planned>
     */
    private function planStages(array $stages, string $qty, ?string $customer): array
    {
        return StagePlan::of($qty, $stages, $this->leftovers, StageLeftovers::owners($customer, $stages, ['supplied' => $this->supplied, 'topUp' => $this->topUp]));
    }

    /**
     * @param  list<RecipeStage>  $stages
     * @param  list<Planned>  $plan
     * @return array<string, array{string, ?numeric-string}> BOM line => component and its need in the base unit; scrap is made, not needed
     */
    private function stageNeeds(EoraPostgresConnection $db, array $stages, array $plan, string $date): array
    {
        $out = [];
        foreach ($stages as $i => $stage) {
            foreach ($stage['lines'] as $n => $l) {
                if ($l['itemType'] !== 'SCRAP') {
                    $out[$l['line']] = [$l['item'], $this->toBase($db, $l['item'], $l['uom'], $l['baseUom'], $plan[$i]['needs'][$n]['qty'], $date)];
                }
            }
        }

        return $out;
    }

    private function reset(): void
    {
        $this->rows = [];
        $this->pending = [];
        $this->itemWarnings = [];
    }

    private function decimals(EoraPostgresConnection $db, string $item): int
    {
        return (int) $db->selectOne('select u.decimals from items i join uoms u on u.id = i.base_uom_id where i.id = ?', [$item])->decimals;
    }

    /** @return numeric-string what work orders from the plan still Draft need of the item (its `wo:` demand) */
    private function woNeed(MpsItemInput $in): string
    {
        $sum = '0';
        foreach ($in->demands as $d) {
            if (str_starts_with($d['key'], 'wo:')) {
                $sum = bcadd($sum, $d['qty'], 6);
            }
        }

        return $sum;
    }

    private function kindOf(EoraPostgresConnection $db, string $item): string
    {
        return in_array($db->selectOne('select item_type from items where id = ?', [$item])->item_type, ['FINISHED', 'SEMI_FINISHED'], true) ? 'MAKE' : 'BUY';
    }

    /** Writes the item's row with the values it was planned from. */
    private function insertItem(EoraPostgresConnection $db, string $item, string $kind, int $level, MpsItemInput $in): string
    {
        return $this->rows[$item] = (string) $db->selectOne(
            'insert into mrp_items (tenant_id, mrp_run_id, item_id, uom_id, kind, level, on_hand, committed, wo_need, safety_stock, lead_time_days, warnings)
             values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::text[]) returning id',
            [$this->runId, $item, $in->uomId, $kind, min($level, self::MAX_LEVEL), $in->onHand, $in->outOfScope,
                $this->woNeed($in),
                $in->safetyStock, $in->leadTimeDays,
                '{'.implode(',', array_keys($this->itemWarnings[$item] ?? [])).'}'],
        )->id;
    }

    /** @param  list<string>  $warnings */
    private function insertOrder(EoraPostgresConnection $db, string $item, string $kind, string $source, ?string $mps, string $week, string $qty, string $due, string $start, ?string $bom, array $warnings, ?string $pairedRouting = null, ?string $customer = null): string
    {
        return (string) $db->selectOne(
            'insert into mrp_orders (tenant_id, mrp_run_id, mrp_item_id, kind, source, mps_planned_order_id, week_start, qty, due_date, start_date, bom_version_id, warnings, paired_routing_version_id, customer_id)
             values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::text[], ?, ?) returning id',
            [$this->runId, $this->rows[$item], $kind, $source, $mps, $week, $qty, $due, $start, $bom, '{'.implode(',', $warnings).'}', $pairedRouting, $customer],
        )->id;
    }

    /** `COMPANY` for company stock, else the owner customer's id. */
    private static function owner(mixed $customer): string
    {
        return $customer === null ? MpsEngine::COMPANY : (string) $customer;
    }

    /** @return list<string> */
    private static function list(string $literal): array
    {
        $inner = trim($literal, '{}');

        return $inner === '' ? [] : explode(',', $inner);
    }
}
