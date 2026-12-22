<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Application;

use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Messages\Message;
use Closure;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;

/**
 * The origin of stock in quality (pending QC, hold, rework, rejected): production, repaired (doc 54 W-4) or back from the
 * customer (doc 45 R-10). One lot is not told apart on the shelf, so each origin is a quantity of the stock line, counted
 * by the database from the marked documents (`eora_stock_pools`). A document takes one origin only: goods back from the
 * customer first, then repaired goods, then production goods, each on its own.
 */
final class StockOrigins
{
    public const string RETURNED = 'RETURNED';

    public const string REPAIRED = 'REPAIRED';

    private const array TABLES = [self::RETURNED => 'customer_return_dispositions', self::REPAIRED => 'repaired_stock_documents'];

    /** Documents of one item and lot in quality are counted one after the other, until the transaction ends. */
    public static function lock(EoraPostgresConnection $db, string $item, ?string $lot): void
    {
        $db->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['qc-returned:'.$item.':'.($lot ?? '')]);
    }

    /**
     * The origin of the quantity a document is about to take from a stock line, null for production goods. More than is left
     * of an origin at once is refused, so a document never mixes them.
     *
     * @param  numeric-string  $qty
     * @param  string  $verb  what the document does, for the refusal (a key of the `verb` terms, e.g. "Decide")
     */
    public static function of(EoraPostgresConnection $db, string $location, string $item, ?string $lot, string $status, string $qty, string $uom, string $field, string $verb): ?string
    {
        self::lock($db, $item, $lot);
        $left = self::left($db, $location, $item, $lot, $status);
        foreach ([self::RETURNED => [self::num($left->returned), 'origin.returnedFirst'], self::REPAIRED => [self::num($left->repaired), 'origin.repairedFirst']] as $origin => [$pool, $refusal]) {
            if (bccomp($pool, '0', 6) <= 0) {
                continue;
            }
            if (bccomp($qty, $pool, 6) > 0) {
                throw ValidationException::withMessages([$field => Message::of($refusal, ['verb' => $verb, 'qty' => $pool, 'unit' => $uom])]);
            }

            if ($status === 'REWORK') {
                self::requireNoReworkOrder($db, $location, $item, $lot, $qty, $field, true);
            }

            return $origin;
        }
        // goods asked for in a release request are still there: they are not production goods because of it
        $production = self::num($left->production);
        if (bccomp($qty, $production, 6) > 0 && bccomp($production, self::num($left->balance), 6) < 0) {
            throw ValidationException::withMessages([$field => Message::of('origin.onlyProduction', ['qty' => $production, 'unit' => $uom])]);
        }
        if ($status === 'REWORK') {
            self::requireNoReworkOrder($db, $location, $item, $lot, $qty, $field, false);
        }

        return null;
    }

    /**
     * What a stock line holds of each origin and no release request asks for yet; production goods as they lie there.
     */
    public static function left(EoraPostgresConnection $db, string $location, string $item, ?string $lot, string $status): stdClass
    {
        return $db->selectOne(
            // what a release request waiting for approval asks is no longer left (its first leg leaves the line: negative)
            "select trim_scale(p.balance - p.returned - p.repaired)::text as production, trim_scale(p.balance)::text as balance,
                    trim_scale(p.returned + coalesce(sum(q.qty) filter (where q.returned), 0))::text as returned,
                    trim_scale(p.repaired + coalesce(sum(q.qty) filter (where not q.returned), 0))::text as repaired
               from eora_stock_pools(?, ?, ?, ?) p
               left join lateral (
                 select (d.request -> 'legs' -> 0 ->> 'qty')::numeric as qty, r.document_id is not null as returned
                   from inventory_documents d
                   left join customer_return_dispositions r on r.document_id = d.id
                   left join repaired_stock_documents x on x.document_id = d.id
                  where d.status = 'SUBMITTED' and d.doc_type = 'QC_DISPOSITION' and coalesce(r.document_id, x.document_id) is not null
                    and d.request -> 'legs' -> 0 ->> 'locationId' = ?::text and d.request -> 'legs' -> 0 ->> 'itemId' = ?::text
                    and d.request -> 'legs' -> 0 ->> 'lotId' is not distinct from ?::text and d.request -> 'legs' -> 0 ->> 'stockStatus' = ?) q on true
              group by p.balance, p.returned, p.repaired",
            [$location, $item, $lot, $status, $location, $item, $lot, $status],
        ) ?? throw new LogicException('The pools of a stock line are one row.');
    }

    /**
     * REWORK goods an open rework order asks for stay where the order names them.
     *
     * @param  numeric-string  $qty
     */
    private static function requireNoReworkOrder(EoraPostgresConnection $db, string $location, string $item, ?string $lot, string $qty, string $field, bool $returned): void
    {
        $orders = self::reworkOrdersShort($db, $location, $item, $lot, $qty, $returned);
        if ($orders !== null) {
            throw ValidationException::withMessages([$field => Message::of('origin.onRework', ['orders' => $orders])]);
        }
    }

    /**
     * The open rework orders of one origin (back from the customer, or not) on a REWORK stock line that would lack goods when
     * $qty of that origin leaves it; null when none would.
     *
     * @param  numeric-string  $qty
     */
    public static function reworkOrdersShort(EoraPostgresConnection $db, string $location, string $item, ?string $lot, string $qty, bool $returned): ?string
    {
        $row = $db->selectOne(
            "select string_agg(o.rwo_no, ', ' order by o.rwo_no) as orders,
                    eora_rework_free(s.l, s.i, s.b, s.r) < s.q as short
               from (select ?::uuid as l, ?::uuid as i, ?::uuid as b, ?::numeric as q, ?::boolean as r) s
               left join rework_orders o on o.location_id = s.l and o.item_id = s.i and o.lot_id is not distinct from s.b and o.status = 'OPEN' and o.customer_return = s.r
              group by s.l, s.i, s.b, s.q, s.r",
            [$location, $item, $lot, $qty, $returned ? 'true' : 'false'],
        );

        return $row !== null && (bool) $row->short && $row->orders !== null ? (string) $row->orders : null;
    }

    /** @return numeric-string */
    public static function num(mixed $value): string
    {
        return is_string($value) && is_numeric($value) ? $value : throw new LogicException('Not a quantity.');
    }

    /** @return ?Closure(string): void marks a document with the origin of what it takes; null for production goods */
    public static function mark(EoraPostgresConnection $db, ?string $origin): ?Closure
    {
        if ($origin === null) {
            return null;
        }
        $table = self::TABLES[$origin] ?? throw new LogicException("Unknown origin {$origin}.");

        return static function (string $document) use ($db, $table): void {
            $db->insert("insert into {$table} (tenant_id, document_id) values ((select c.tenant from ctx_api.context() c), ?)", [$document]);
        };
    }
}
