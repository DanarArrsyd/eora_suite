<?php

declare(strict_types=1);

namespace App\Modules\Planning\Mps;

use DateTimeImmutable;

/**
 * The MPS netting of one plant (doc 23 §4–§6, D-046, D-123, BR-PLN-05), pure: no database, so the F-1 regression
 * (#65) and the daily rules are unit tested on their own.
 *
 * Per FG item, day by day over the horizon (ISO weeks from `horizonStart`):
 *   PAB(start) = on hand − allocations outside the horizon − safety stock (NULL = NOT CONFIGURED = 0)
 *   each day: + projected supply of that day (QC released, remaining WO output), then − each demand of that day
 *   (firm before forecast); a demand the PAB does not cover is a shortage: it is pegged and the PAB set back to 0.
 * A receipt later than a due date therefore never covers it (G-MPS-4). Lot-for-lot per week: the planned order of a
 * week is the sum of its shortages, due on its first shortage day (the earliest uncovered daily due date) and started
 * the item's production lead time in working days before (NULL = not configured = 0). Opening FG is used once (F-1),
 * allocations inside the horizon stay covered by their own demand (F-2), Before Check may be dated provisional supply (D-134).
 *
 * Owners (D-141, D-156, doc 39 §3.2): the PAB is kept per owner, `COMPANY` or a customer id. Supply goes to its owner's
 * pool; a customer's demand takes that customer's own pool first (D-1), then the shared company pool (D-2: demand of a
 * day in order firm, forecast, then customer code); what neither covers is short and planned (one order per week, pegged
 * to the demand). Safety stock is held in company stock only (D-5); a customer's surplus stays that customer's. Without
 * owners everything is company stock and the plan is the aggregate one. A customer in `noTopUp` (it supplies this material
 * itself and company material may not top it up, D-3) never takes the company pool: what its own pool lacks is short.
 * Quantities are decimal strings (scale 6, bcmath).
 */
final readonly class MpsEngine
{
    public const string COMPANY = 'COMPANY';

    private const int SCALE = 6;

    public function __construct(private WorkingDays $days) {}

    /**
     * @param  array{onHand: numeric-string, outOfScope: numeric-string, safetyStock: ?numeric-string, leadTimeDays: ?int,
     *               owners?: array<string, array{onHand: numeric-string, outOfScope: numeric-string}>,
     *               demands: list<array{key: string, kind: 'FIRM'|'FORECAST'|'REPLACEMENT', date: string, qty: numeric-string, customer?: ?string, customerCode?: ?string}>,
     *               supplies: list<array{key: string, kind: string, date: string, qty: numeric-string, owner?: ?string}>,
     *               noTopUp?: list<string>}  $item
     * @param  array<string, numeric-string>  $lots  week => what that week's order makes of this item when it makes another
     *                                               part too (MpsPairPlanner), at least the week's shortage: the rest is company stock
     * @return array{opening: numeric-string,
     *               demands: list<array{key: string, kind: string, date: string, originalDate: string, qty: numeric-string, customer: ?string, customerCode: ?string}>,
     *               supplies: list<array{key: string, kind: string, date: string, originalDate: string, qty: numeric-string, owner: string}>,
     *               buckets: list<array{weekStart: string, opening: numeric-string, firm: numeric-string, forecast: numeric-string, receipts: numeric-string, planned: numeric-string, closing: numeric-string}>,
     *               plannedOrders: list<array{weekStart: string, qty: numeric-string, dueDate: string, startDate: string, pegs: list<array{demand: ?string, qty: numeric-string}>}>,
     *               owners: array<string, array{opening: numeric-string, receipts: numeric-string, demand: numeric-string, fromOwn: numeric-string, fromCompany: numeric-string, short: numeric-string, closing: numeric-string}>}
     */
    public function plan(array $item, string $horizonStart, int $weeks, string $today, ?int $decimals = null, array $lots = []): array
    {
        $end = (new DateTimeImmutable($horizonStart))->modify('+'.(7 * $weeks - 1).' days')->format('Y-m-d');
        $demands = self::inside($item['demands'], $today, $end);
        // past due first (its original date), then firm before forecast, then customer code (D-2)
        usort($demands, static fn (array $a, array $b) => [$a['date'], $a['originalDate'], $a['kind'] === 'FORECAST' ? 1 : 0, $a['customerCode'] ?? '', $a['key']]
            <=> [$b['date'], $b['originalDate'], $b['kind'] === 'FORECAST' ? 1 : 0, $b['customerCode'] ?? '', $b['key']]);
        $supplies = self::inside($item['supplies'], $today, $end);
        usort($supplies, static fn (array $a, array $b) => [$a['date'], $a['key']] <=> [$b['date'], $b['key']]);

        // each owner's opening: company stock carries the safety stock (D-5); a customer's own never goes below zero
        $positions = ($item['owners'] ?? []) !== [] ? $item['owners'] : [self::COMPANY => ['onHand' => $item['onHand'], 'outOfScope' => $item['outOfScope']]];
        $positions[self::COMPANY] ??= ['onHand' => '0', 'outOfScope' => '0'];
        $pool = [];
        $owners = [];
        foreach ($positions as $owner => $p) {
            $start = bcsub($p['onHand'], $p['outOfScope'], self::SCALE);
            $start = $owner === self::COMPANY ? bcsub($start, $item['safetyStock'] ?? '0', self::SCALE) : self::positive($start);
            $pool[(string) $owner] = $start;
            $owners[(string) $owner] = new MpsOwnerPosition($start);
        }
        foreach ([...array_column($supplies, 'owner'), ...array_map(static fn (array $d) => $d['customer'] ?? self::COMPANY, $demands)] as $owner) {
            $pool[$owner] ??= '0';
            $owners[$owner] ??= new MpsOwnerPosition;
        }
        ksort($pool);
        ksort($owners);
        $noTopUp = array_flip($item['noTopUp'] ?? []);
        $opening = self::total($pool);
        $buckets = [];
        $orders = [];
        $di = 0;
        $si = 0;
        for ($w = 0; $w < $weeks; $w++) {
            $monday = (new DateTimeImmutable($horizonStart))->modify("+{$w} weeks");
            $bucket = ['weekStart' => $monday->format('Y-m-d'), 'opening' => self::total($pool), 'firm' => '0', 'forecast' => '0', 'receipts' => '0', 'planned' => '0', 'closing' => '0'];
            $order = null;
            for ($d = 0; $d < 7; $d++) {
                $day = $monday->modify("+{$d} days")->format('Y-m-d');
                for (; $si < count($supplies) && $supplies[$si]['date'] === $day; $si++) {
                    $s = $supplies[$si];
                    $pool[$s['owner']] = bcadd($pool[$s['owner']], $s['qty'], self::SCALE);
                    $owners[$s['owner']]->receipts = bcadd($owners[$s['owner']]->receipts, $s['qty'], self::SCALE);
                    $bucket['receipts'] = bcadd($bucket['receipts'], $s['qty'], self::SCALE);
                }
                // a negative company opening (safety stock above stock) not covered by the day's receipts is short on the plan's first day
                if ($day === $today && bccomp($pool[self::COMPANY], '0', self::SCALE) < 0) {
                    $owners[self::COMPANY]->short = bcsub($owners[self::COMPANY]->short, $pool[self::COMPANY], self::SCALE);
                    [$order, $pool[self::COMPANY]] = $this->cover($order, $day, $pool[self::COMPANY], null, $decimals);
                }
                for (; $di < count($demands) && $demands[$di]['date'] === $day; $di++) {
                    $dm = $demands[$di];
                    // what is owed for a customer return is firm (doc 45 §3.2)
                    $field = $dm['kind'] === 'FORECAST' ? 'forecast' : 'firm';
                    $bucket[$field] = bcadd($bucket[$field], $dm['qty'], self::SCALE);
                    $customer = $dm['customer'] ?? self::COMPANY;
                    $owners[$customer]->demand = bcadd($owners[$customer]->demand, $dm['qty'], self::SCALE);
                    // the customer's own first (D-1), then the shared company pool (D-2)
                    $left = $dm['qty'];
                    $own = $this->take($pool, $customer, $left);
                    $owners[$customer]->fromOwn = bcadd($owners[$customer]->fromOwn, $own, self::SCALE);
                    if ($customer !== self::COMPANY && ! isset($noTopUp[$customer])) {
                        $shared = $this->take($pool, self::COMPANY, $left);
                        $owners[$customer]->fromCompany = bcadd($owners[$customer]->fromCompany, $shared, self::SCALE);
                        // the company row counts what its own stock served
                        $owners[self::COMPANY]->fromOwn = bcadd($owners[self::COMPANY]->fromOwn, $shared, self::SCALE);
                    }
                    if (bccomp($left, '0', self::SCALE) > 0) {
                        $owners[$customer]->short = bcadd($owners[$customer]->short, $left, self::SCALE);
                        // what rounding the order adds is company stock: it serves the next demand of anyone
                        [$order, $rest] = $this->cover($order, $day, bcmul($left, '-1', self::SCALE), $dm['key'], $decimals);
                        $pool[self::COMPANY] = bcadd($pool[self::COMPANY], $rest, self::SCALE);
                    }
                }
            }
            if ($order !== null) {
                $bucket['planned'] = $order['qty'];
                $order['weekStart'] = $bucket['weekStart'];
                $order['startDate'] = $this->days->back($order['dueDate'], $item['leadTimeDays'] ?? 0);
                $orders[] = $order;
            }
            if (isset($lots[$bucket['weekStart']])) {
                $pool[self::COMPANY] = bcadd($pool[self::COMPANY], bcsub($lots[$bucket['weekStart']], $order['qty'] ?? '0', self::SCALE), self::SCALE);
            }
            $bucket['closing'] = self::total($pool);
            $buckets[] = $bucket;
        }
        foreach ($pool as $owner => $qty) {
            $owners[$owner]->closing = $qty;
        }

        return ['opening' => $opening, 'demands' => $demands, 'supplies' => $supplies, 'buckets' => $buckets, 'plannedOrders' => $orders,
            'owners' => array_map(static fn (MpsOwnerPosition $o) => $o->toArray(), $owners)];
    }

    /**
     * Takes up to $left from the owner's pool (never below zero) and lowers $left by it.
     *
     * @param  array<string, numeric-string>  $pool
     * @param  numeric-string  $left
     * @return numeric-string what was taken
     */
    private function take(array &$pool, string $owner, string &$left): string
    {
        $available = self::positive($pool[$owner]);
        $taken = bccomp($available, $left, self::SCALE) < 0 ? $available : $left;
        $pool[$owner] = bcsub($pool[$owner], $taken, self::SCALE);
        $left = bcsub($left, $taken, self::SCALE);

        return $taken;
    }

    /**
     * @param  numeric-string  $qty
     * @return numeric-string
     */
    private static function positive(string $qty): string
    {
        return bccomp($qty, '0', self::SCALE) > 0 ? $qty : '0';
    }

    /**
     * @param  array<string, numeric-string>  $pool
     * @return numeric-string
     */
    private static function total(array $pool): string
    {
        $sum = '0';
        foreach ($pool as $qty) {
            $sum = bcadd($sum, $qty, self::SCALE);
        }

        return $sum;
    }

    /**
     * Past dates are today's (past due); dates beyond the horizon and empty quantities are not this plan's.
     *
     * @param  list<array{key: string, kind: string, date: string, qty: numeric-string, customer?: ?string, customerCode?: ?string, owner?: ?string}>  $rows
     * @return list<array{key: string, kind: string, date: string, originalDate: string, qty: numeric-string, customer: ?string, customerCode: ?string, owner: string}>
     */
    private static function inside(array $rows, string $today, string $end): array
    {
        $out = [];
        foreach ($rows as $r) {
            $date = max($r['date'], $today);
            if ($date <= $end && bccomp($r['qty'], '0', self::SCALE) > 0) {
                $out[] = ['key' => $r['key'], 'kind' => $r['kind'], 'date' => $date, 'originalDate' => $r['date'], 'qty' => $r['qty'],
                    'customer' => $r['customer'] ?? null, 'customerCode' => $r['customerCode'] ?? null, 'owner' => $r['owner'] ?? self::COMPANY];
            }
        }

        return $out;
    }

    /**
     * Covers a negative balance: the shortage is pegged; the order grows by it, rounded up to $decimals when given (a work
     * order counts in its unit's decimals), and what the rounding adds stays in the balance for the next demand.
     *
     * @param  ?array{weekStart: string, qty: numeric-string, dueDate: string, startDate: string, pegs: list<array{demand: ?string, qty: numeric-string}>}  $order
     * @param  numeric-string  $pab
     * @return array{0: array{weekStart: string, qty: numeric-string, dueDate: string, startDate: string, pegs: list<array{demand: ?string, qty: numeric-string}>}, 1: numeric-string}
     */
    private function cover(?array $order, string $day, string $pab, ?string $demand, ?int $decimals): array
    {
        $short = bcmul($pab, '-1', self::SCALE);
        $make = $short;
        if ($decimals !== null) {
            $down = bcadd($short, '0', $decimals);
            $make = bccomp($down, $short, self::SCALE) < 0 ? bcadd($down, bcpow('10', (string) -$decimals, $decimals), self::SCALE) : bcadd($down, '0', self::SCALE);
        }
        $order = $this->short($order, $day, $short, $demand);
        $order['qty'] = bcadd(bcsub($order['qty'], $short, self::SCALE), $make, self::SCALE);

        return [$order, bcsub($make, $short, self::SCALE)];
    }

    /**
     * @param  ?array{weekStart: string, qty: numeric-string, dueDate: string, startDate: string, pegs: list<array{demand: ?string, qty: numeric-string}>}  $order
     * @param  numeric-string  $qty
     * @return array{weekStart: string, qty: numeric-string, dueDate: string, startDate: string, pegs: list<array{demand: ?string, qty: numeric-string}>}
     */
    private function short(?array $order, string $day, string $qty, ?string $demand): array
    {
        $order ??= ['weekStart' => '', 'qty' => '0', 'dueDate' => $day, 'startDate' => $day, 'pegs' => []];
        $order['qty'] = bcadd($order['qty'], $qty, self::SCALE);
        $order['pegs'][] = ['demand' => $demand, 'qty' => $qty];

        return $order;
    }
}
