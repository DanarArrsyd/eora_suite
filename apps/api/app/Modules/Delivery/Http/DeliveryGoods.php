<?php

declare(strict_types=1);

namespace App\Modules\Delivery\Http;

use App\Modules\Inventory\Contracts\PostingLeg;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Messages\Message;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;

/**
 * Goods on their way to a customer (D-115): what a schedule line or replacement obligation still needs, what is staged for
 * it, the legs that move them and the allocations a pick consumes. Shared by the step-by-step screens and by Ship (D-171).
 */
trait DeliveryGoods
{
    private const string SCHEDULE_LINE = 'SCHEDULE_LINE';

    private const string REPLACEMENT = 'REPLACEMENT';

    /** The movement column naming each kind of demand. */
    private const array COLUMN = [self::SCHEDULE_LINE => 'schedule_line_id', self::REPLACEMENT => 'replacement_obligation_id'];

    /**
     * Consumed before the posting, so the picked quantity is no longer held back as allocated; the rest of a partly picked
     * allocation stays allocated as its own row.
     *
     * @param  list<array{stdClass, numeric-string}>  $consumed  each allocation (`id`, `qty`) with what is picked of it
     */
    private function consume(EoraPostgresConnection $db, array $consumed): void
    {
        foreach ($consumed as [$a, $qty]) {
            $db->update("update stock_allocations set status = 'CONSUMED' where id = ?", [$a->id]);
            $rest = bcsub(self::num((string) $a->qty), $qty, 6);
            if (bccomp($rest, '0', 6) > 0) {
                $db->insert(
                    'insert into stock_allocations (tenant_id, balance_id, demand_type, demand_id, qty, split_from)
                     select tenant_id, balance_id, demand_type, demand_id, ?, id from stock_allocations where id = ?',
                    [$rest, $a->id],
                );
            }
        }
    }

    /** The staged stock line with its unit and what is staged there for the schedule line or obligation (422 otherwise). */
    private function stagedFor(EoraPostgresConnection $db, string $type, string $demand, string $stock, string $plant, string $field): stdClass
    {
        $column = self::COLUMN[$type];

        return $db->selectOne(
            "select b.location_id, b.item_id, b.lot_id, u.code as uom, u.decimals,
                    trim_scale(coalesce((select sum(m.qty_signed) from inventory_movements m where m.{$column} = ? and m.location_id = b.location_id
                                            and m.item_id = b.item_id and m.lot_id is not distinct from b.lot_id), 0))::text as staged
               from stock_balances b join locations l on l.id = b.location_id join items i on i.id = b.item_id join uoms u on u.id = i.base_uom_id
              where b.id = ? and b.plant_id = ? and l.location_type = 'STAGING' and b.stock_status = 'UNRESTRICTED'",
            [$demand, $stock, $plant],
        ) ?? throw ValidationException::withMessages([$field => Message::of('staged.goods')]);
    }

    /**
     * Both legs of a move of unrestricted goods serving a schedule line or an obligation.
     *
     * @param  numeric-string  $qty
     * @return list<PostingLeg>
     */
    private static function legs(string $code, string $from, string $to, stdClass $stock, string $qty, string $type, string $demand): array
    {
        $line = $type === self::SCHEDULE_LINE ? $demand : null;
        $obligation = $type === self::REPLACEMENT ? $demand : null;

        return [
            new PostingLeg($code, $from, (string) $stock->item_id, $stock->lot_id, 'UNRESTRICTED', '-'.$qty, scheduleLineId: $line, replacementObligationId: $obligation),
            new PostingLeg($code, $to, (string) $stock->item_id, $stock->lot_id, 'UNRESTRICTED', $qty, scheduleLineId: $line, replacementObligationId: $obligation),
        ];
    }

    /**
     * What the schedule line or obligation still needs allocated: required − (allocated + staged + delivered), never below zero.
     *
     * @return numeric-string
     */
    private function toAllocate(EoraPostgresConnection $db, stdClass $s): string
    {
        $committed = self::num((string) $db->selectOne(
            'select '.($s->type === self::REPLACEMENT ? 'eora_replacement_committed' : 'eora_schedule_line_committed').'((select c.tenant from ctx_api.context() c), ?)::text as q', [$s->id])->q);
        $need = bcsub(self::num((string) $s->required), $committed, 6);

        return bccomp($need, '0', 6) > 0 ? $need : '0';
    }

    private function location(EoraPostgresConnection $db, string $plant, string $type, ?string $id, string $field): string
    {
        $row = $id !== null
            ? $db->selectOne("select id from locations where id = ? and plant_id = ? and location_type = ? and status = 'ACTIVE' for share", [strtolower($id), $plant, $type])
            : $db->selectOne("select id from locations where plant_id = ? and location_type = ? and status = 'ACTIVE' order by code limit 1 for share", [$plant, $type]);

        return (string) ($row ?? throw ValidationException::withMessages([$field => Message::of('location.ofKind', ['kind' => $type])]))->id;
    }

    /** @return numeric-string */
    private static function num(mixed $value): string
    {
        return is_string($value) && is_numeric($value) ? $value : throw new LogicException('Not a quantity.');
    }

    private static function plain(string $qty): string
    {
        return str_contains($qty, '.') ? (rtrim(rtrim($qty, '0'), '.') ?: '0') : $qty;
    }
}
