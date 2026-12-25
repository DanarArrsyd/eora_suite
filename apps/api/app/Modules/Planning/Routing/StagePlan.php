<?php

declare(strict_types=1);

namespace App\Modules\Planning\Routing;

use App\Modules\Planning\Recovery\RecoveryCalculation;
use LogicException;

/**
 * How much each process of a part has to make for a quantity (A22 PR-2, D-173 (3), (6), D-174, doc 58 §4.2, §4.4): from the
 * last process back, what the next one needs less the leftovers that are there. A process that uses sheets makes whole sheets;
 * coil is never rounded. The release of a work order, Generate SPK, Daily Recovery and MRP all ask here, so they agree.
 *
 * @phpstan-type Line array{line: string, per: numeric-string, sheet: bool, perSheet: ?numeric-string}
 * @phpstan-type Stage array{output: ?string, lines: list<Line>}
 * @phpstan-type Planned array{planned: numeric-string, fromStock: array<string, numeric-string>, needs: list<array{line: string, qty: numeric-string}>, surplus: numeric-string}
 */
final class StagePlan
{
    /**
     * @param  numeric-string  $qty  what the last process has to make; made whole by the caller (`whole`)
     * @param  list<Stage>  $stages  in routing order
     * @param  array<string, numeric-string>  $leftovers  "<owner>|<item>" => pieces; what is used is taken out
     * @param  list<string>  $owners  whose leftovers may be used, in this order
     * @return list<Planned> `fromStock` by owner: leftovers of the process before; `surplus`: what whole sheets make too much
     */
    public static function of(string $qty, array $stages, array &$leftovers, array $owners): array
    {
        $out = [];
        $next = $qty;
        $last = count($stages) - 1;
        for ($i = $last; $i >= 0; $i--) {
            $planned = $i === $last ? $next : self::up($next, $stages[$i]['lines']);
            $needs = [];
            foreach ($stages[$i]['lines'] as $line) {
                $needs[] = ['line' => $line['line'], 'qty' => self::need($planned, $line)];
            }
            $fromStock = [];
            $rest = $planned;
            $input = $i === 0 ? null : ($stages[$i - 1]['output'] ?? throw new LogicException('A process before another makes an item.'));
            foreach ($input === null ? [] : $owners as $owner) {
                $there = $leftovers["{$owner}|{$input}"] ?? '0';
                $take = bccomp($there, $rest, 6) < 0 ? $there : $rest;
                if (bccomp($take, '0', 6) > 0) {
                    $fromStock[$owner] = $take;
                    $leftovers["{$owner}|{$input}"] = bcsub($there, $take, 6);
                    $rest = bcsub($rest, $take, 6);
                }
            }
            $out[$i] = ['planned' => $planned, 'fromStock' => $fromStock, 'needs' => $needs, 'surplus' => bcsub($planned, $next, 6)];
            $next = $rest;
        }
        ksort($out);

        return array_values($out);
    }

    /**
     * The quantity a work order is made for: whole sheets when its last process uses them (D-174), else as asked.
     *
     * @param  numeric-string  $qty
     * @param  list<Stage>  $stages
     * @return numeric-string
     */
    public static function whole(string $qty, array $stages): string
    {
        return $stages === [] ? $qty : self::up($qty, $stages[count($stages) - 1]['lines']);
    }

    /**
     * The same, down: what a material that is short still makes in whole sheets.
     *
     * @param  numeric-string  $qty
     * @param  list<Stage>  $stages
     * @return numeric-string
     */
    public static function wholeDown(string $qty, array $stages): string
    {
        $per = $stages === [] ? null : self::perSheet($stages[count($stages) - 1]['lines']);

        return $per === null ? $qty : bcmul(bcdiv($qty, $per, 0), $per, 6);
    }

    /**
     * @param  numeric-string  $qty
     * @param  list<Line>  $lines
     * @return numeric-string
     */
    private static function up(string $qty, array $lines): string
    {
        $per = self::perSheet($lines);

        return $per === null ? $qty : bcmul(self::sheets($qty, $per), $per, 6);
    }

    /**
     * The sheet a process is planned in: with several, the one that gives most pieces, so a quantity once rounded stays as it
     * is; the others are asked for whole as well.
     *
     * @param  list<Line>  $lines
     * @return ?numeric-string
     */
    private static function perSheet(array $lines): ?string
    {
        $most = null;
        foreach ($lines as $line) {
            $most = $line['perSheet'] !== null && ($most === null || bccomp($line['perSheet'], $most, 6) > 0) ? $line['perSheet'] : $most;
        }

        return $most;
    }

    /**
     * @param  numeric-string  $planned
     * @param  Line  $line
     * @return numeric-string in the unit of the BOM line
     */
    private static function need(string $planned, array $line): string
    {
        if ($line['perSheet'] !== null) {
            return self::sheets($planned, $line['perSheet']);
        }
        $need = self::round(bcmul($planned, $line['per'], 12));

        return $line['sheet'] ? RecoveryCalculation::ceil($need) : $need;
    }

    /**
     * @param  numeric-string  $qty
     * @param  numeric-string  $perSheet
     * @return numeric-string
     */
    private static function sheets(string $qty, string $perSheet): string
    {
        $sheets = bcdiv($qty, $perSheet, 0);

        return bccomp(bcmul($sheets, $perSheet, 6), $qty, 6) < 0 ? bcadd($sheets, '1', 0) : $sheets;
    }

    /**
     * Half up to 6 decimals, as the database rounds the need of a material line.
     *
     * @param  numeric-string  $value  never below zero
     * @return numeric-string
     */
    private static function round(string $value): string
    {
        return bcadd($value, '0.0000005', 6);
    }
}
