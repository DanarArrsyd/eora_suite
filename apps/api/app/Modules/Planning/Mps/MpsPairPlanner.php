<?php

declare(strict_types=1);

namespace App\Modules\Planning\Mps;

use App\Modules\Planning\Routing\PairedOutputs;
use DateTimeImmutable;

/**
 * Two finished parts made together (D-164 R-6), pure like MpsEngine: each side is netted from its own demand, stock and
 * supply; per week one planned order makes both, the larger side's need rounded up to whole cycles, due on the earlier
 * uncovered day, and what a side does not need carries on as company stock. The lead time is the main item's (its routing
 * makes both). A week whose order would start while no paired routing is in force is planned per side, as any other part.
 */
final readonly class MpsPairPlanner
{
    public function __construct(private MpsEngine $engine, private WorkingDays $days) {}

    /**
     * @param  callable(string): ?array{id: string, perCycle: numeric-string}  $recipe  the paired routing in force on a day
     * @return array{main: array<string, mixed>, second: array<string, mixed>,
     *               orders: list<array{weekStart: string, qty: numeric-string, dueDate: string, startDate: string, routing: string, pegs: list<array{demand: ?string, qty: numeric-string}>}>}
     *               both sides' plans (their `plannedOrders` only those made apart) and the orders making both
     */
    public function plan(MpsItemInput $main, MpsItemInput $second, string $horizonStart, int $weeks, string $today, callable $recipe): array
    {
        $run = fn (MpsItemInput $side, array $lots): array => $this->engine->plan($side->forEngine(), $horizonStart, $weeks, $today, null, $lots);
        $lots = []; // week => pieces of each side its joint order makes
        $orders = [];
        $pegs = []; // week => what its joint order covers
        for ($w = 0; $w < $weeks; $w++) {
            $week = (new DateTimeImmutable($horizonStart))->modify("+{$w} weeks")->format('Y-m-d');
            $due = null;
            $need = '0';
            foreach ([$main, $second] as $side) {
                foreach ($run($side, $lots)['plannedOrders'] as $o) {
                    if ($o['weekStart'] === $week) {
                        $due = $due === null ? $o['dueDate'] : min($due, $o['dueDate']);
                        $need = bccomp($o['qty'], $need, 6) > 0 ? $o['qty'] : $need;
                    }
                }
            }
            if ($due === null) {
                continue;
            }
            $start = $this->days->back($due, $main->leadTimeDays ?? 0);
            $routing = $recipe(max($start, $today));
            if ($routing === null) {
                continue;
            }
            $lots[$week] = PairedOutputs::roundUp($need, $routing['perCycle']);
            $orders[$week] = ['weekStart' => $week, 'qty' => $lots[$week], 'dueDate' => $due, 'startDate' => $start, 'routing' => $routing['id']];
            $pegs[$week] = [];
        }
        $plans = ['main' => $run($main, $lots), 'second' => $run($second, $lots)];
        foreach ($plans as $side => $plan) {
            $apart = [];
            foreach ($plan['plannedOrders'] as $o) {
                if (! isset($orders[$o['weekStart']])) {
                    $apart[] = $o;

                    continue;
                }
                foreach ($o['pegs'] as $peg) {
                    // both sides' safety stock is one peg of the order: the larger one
                    $key = $peg['demand'] ?? '';
                    $known = $pegs[$o['weekStart']][$key] ?? null;
                    $pegs[$o['weekStart']][$key] = $known !== null && bccomp($known['qty'], $peg['qty'], 6) >= 0 ? $known : $peg;
                }
            }
            $plans[$side]['plannedOrders'] = $apart;
        }

        return $plans + ['orders' => array_map(static fn (array $o): array => [...$o, 'pegs' => array_values($pegs[$o['weekStart']])], array_values($orders))];
    }
}
