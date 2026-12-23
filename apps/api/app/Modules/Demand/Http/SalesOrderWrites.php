<?php

declare(strict_types=1);

namespace App\Modules\Demand\Http;

use App\Platform\Access\Authorizer;
use App\Platform\Access\Scope;
use App\Platform\Audit\AuditRecorder;
use App\Platform\Calendar\BusinessCalendar;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Http\Concurrency;
use App\Platform\Messages\Message;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;

/**
 * What the Sales Order page and the Kanban table write alike (D-034, D-108, D-171): a checked order line with its customer
 * PO reference, its schedule lines, and the order's version and audit summary.
 *
 * @property-read Authorizer $authorizer
 * @property-read AuditRecorder $audit
 * @property-read BusinessCalendar $calendar
 */
trait SalesOrderWrites
{
    /** A new DRAFT order; its number is taken now and never reused (D-049). `$plant` has `id` and `code`. */
    private function openOrder(EoraPostgresConnection $db, stdClass $plant, string $customer, ?string $note): string
    {
        $year = (int) substr($this->today($db, (string) $plant->id), 0, 4);
        $number = (int) $db->selectOne(
            "insert into document_counters (tenant_id, plant_id, doc_type, year, last_no) values ((select c.tenant from ctx_api.context() c), ?, 'SALES_ORDER', ?, 1)
             on conflict (tenant_id, plant_id, doc_type, year) do update set last_no = document_counters.last_no + 1 returning last_no",
            [$plant->id, $year],
        )->last_no;
        $soNo = sprintf('SO-%s-%d-%04d', $plant->code, $year, $number);
        $id = (string) $db->selectOne(
            'insert into sales_order_headers (tenant_id, plant_id, customer_id, so_no, note) values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?) returning id',
            [$plant->id, $customer, $soNo, $note],
        )->id;
        $this->audit->record($db, 'sales_order.created', 'sales_order', $id, null, $this->state($db, 'sales_order_headers', $id), ['soNo' => $soNo], (string) $plant->id);

        return $id;
    }

    /**
     * A line of the request, checked: the mapping (customer, active on the plant's today, finished item), the PO
     * reference and its schedule lines.
     *
     * @param  array<string, mixed>  $line
     * @return array{mapping: stdClass, poNo: string, poLine: string, schedules: list<array{date: string, qty: string}>}
     */
    private function checkedLine(EoraPostgresConnection $db, stdClass $so, array $line, string $path, string $today, bool $replacing): array
    {
        $at = static fn (string $field) => $path === '' ? $field : "{$path}.{$field}";
        $mapping = $db->selectOne(
            'select ci.id, ci.item_id, ci.customer_id, ci.status, ci.effective_from::text, ci.effective_to::text, i.item_type, i.status as item_status, i.base_uom_id, u.code as uom, u.decimals
               from customer_items ci join items i on i.id = ci.item_id join uoms u on u.id = i.base_uom_id where ci.id = ?',
            [strtolower((string) $line['customerItemId'])],
        );
        if ($mapping === null || (string) $mapping->customer_id !== (string) $so->customer_id) {
            throw ValidationException::withMessages([$at('customerItemId') => Message::of('order.customerPart')]);
        }
        if ($mapping->status !== 'ACTIVE' || $mapping->effective_from > $today || ($mapping->effective_to !== null && $mapping->effective_to < $today)) {
            throw ValidationException::withMessages([$at('customerItemId') => Message::of('order.mappingInactive')]);
        }
        if ($mapping->item_type !== 'FINISHED' || $mapping->item_status !== 'ACTIVE') {
            throw ValidationException::withMessages([$at('customerItemId') => Message::of('order.finishedOnly')]);
        }
        $poNo = trim((string) $line['customerPoNo']);
        $poLine = trim((string) $line['customerPoLine']);
        if ($poNo === '') {
            throw ValidationException::withMessages([$at('customerPoNo') => Message::of('order.poNo')]);
        }
        if ($poLine === '') {
            throw ValidationException::withMessages([$at('customerPoLine') => Message::of('order.poLine')]);
        }
        // BR-DEM-05 holds across the tenant, without case; the other order is named only to a reader of its plant. A draft's
        // own lines are being replaced, so they do not count; a line added to a confirmed order meets its siblings too.
        $taken = $db->selectOne(
            "select h.id, h.so_no, h.plant_id, p.company_id from sales_order_lines l join sales_order_headers h on h.id = l.sales_order_id join plants p on p.id = h.plant_id
              where l.customer_id = ? and upper(l.customer_po_no) = upper(?) and upper(l.customer_po_line) = upper(?) and l.status = 'ACTIVE'
                and (not ?::boolean or l.sales_order_id <> ?)",
            [$so->customer_id, $poNo, $poLine, $replacing, $so->id],
        );
        if ($taken !== null && (string) $taken->id === (string) $so->id) {
            throw ValidationException::withMessages([$at('customerPoLine') => Message::of('order.poLineTwice')]);
        }
        if ($taken !== null) {
            $readable = array_filter($this->authorizer->scopes($db, self::VIEW), static fn (Scope $s) => $s->covers(Scope::plant((string) $taken->plant_id, (string) $taken->company_id)));
            throw ValidationException::withMessages([$at('customerPoLine') => $readable !== []
                ? Message::of('order.poLineOn', ['po' => $poNo, 'line' => $poLine, 'order' => $taken->so_no])
                : Message::of('order.poLineElsewhere', ['po' => $poNo, 'line' => $poLine])]);
        }
        $unit = (object) ['uom' => $mapping->uom, 'decimals' => $mapping->decimals];
        $schedules = [];
        foreach ($line['schedules'] as $j => $schedule) {
            $schedules[] = $this->checkedSchedule($schedule, $unit, $today, $at("schedules.{$j}"));
        }

        return ['mapping' => $mapping, 'poNo' => $poNo, 'poLine' => $poLine, 'schedules' => $schedules];
    }

    /**
     * @param  array<string, mixed>  $schedule
     * @return array{date: string, qty: string}
     */
    private function checkedSchedule(array $schedule, stdClass $unit, string $today, string $path): array
    {
        $at = static fn (string $field) => $path === '' ? $field : "{$path}.{$field}";
        $date = (string) $schedule['requirementDate'];
        if ($date < $today) {
            throw ValidationException::withMessages([$at('requirementDate') => Message::of('order.dateFrom', ['today' => $today])]);
        }
        $qty = (string) $schedule['qty'];
        if (! is_numeric($qty) || bccomp($qty, '0', 6) <= 0) {
            throw ValidationException::withMessages([$at('qty') => Message::of('qty.aboveZero')]);
        }
        $dot = strpos($qty, '.');
        $decimals = $dot === false ? 0 : strlen(rtrim(substr($qty, $dot + 1), '0'));
        if ($decimals > (int) $unit->decimals) {
            throw ValidationException::withMessages([$at('qty') => (int) $unit->decimals === 0
                ? Message::of('unit.whole', ['unit' => $unit->uom])
                : Message::of('unit.decimals', ['unit' => $unit->uom, 'decimals' => $unit->decimals])]);
        }

        return ['date' => $date, 'qty' => $qty];
    }

    /** @param  array{mapping: stdClass, poNo: string, poLine: string, schedules: list<array{date: string, qty: string}>}  $line */
    private function insertLine(EoraPostgresConnection $db, stdClass $so, int $lineNo, array $line, string $status): string
    {
        try {
            $id = (string) $db->selectOne(
                'insert into sales_order_lines (tenant_id, sales_order_id, customer_id, plant_id, line_no, customer_item_id, item_id, uom_id, customer_po_no, customer_po_line)
                 values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?, ?, ?, ?, ?) returning id',
                [$so->id, $so->customer_id, $so->plant_id, $lineNo, $line['mapping']->id, $line['mapping']->item_id, $line['mapping']->base_uom_id, $line['poNo'], $line['poLine']],
            )->id;
        } catch (QueryException $e) {
            if ($e->getCode() === '23505') {
                throw ValidationException::withMessages(['customerPoLine' => Message::of('order.poLineElsewhere', ['po' => $line['poNo'], 'line' => $line['poLine']])]);
            }
            throw $e;
        }
        foreach ($line['schedules'] as $n => $schedule) {
            $this->insertSchedule($db, $so, $id, $lineNo, (string) $line['mapping']->base_uom_id, $n + 1, $schedule, $status);
        }

        return $id;
    }

    /** @param  array{date: string, qty: string}  $schedule */
    private function insertSchedule(EoraPostgresConnection $db, stdClass $so, string $lineId, int $lineNo, string $uom, int $no, array $schedule, string $status): string
    {
        return (string) $db->selectOne(
            "insert into delivery_schedule_lines (tenant_id, so_line_id, plant_id, schedule_no, schedule_type, source_document_type, source_document_no, source_line_ref,
                                                  requirement_date, required_qty, uom_id, status)
             values ((select c.tenant from ctx_api.context() c), ?, ?, ?, 'MANUAL', 'SALES_ORDER', ?, ?, ?, ?, ?, ?) returning id",
            [$lineId, $so->plant_id, $no, $so->so_no, "{$lineNo}/{$no}", $schedule['date'], $schedule['qty'], $uom, $status],
        )->id;
    }

    /** The order's version moves with every change of its lines, so If-Match on the order covers them. */
    private function bump(EoraPostgresConnection $db, stdClass $so, int $expected): void
    {
        if ($db->update('update sales_order_headers set note = note where id = ? and version = ?', [$so->id, $expected]) === 0) {
            throw Concurrency::conflict();
        }
    }

    private function today(EoraPostgresConnection $db, string $plant): string
    {
        return $this->calendar->resolve($db, $plant, new DateTimeImmutable)->calendarDate;
    }

    private function actor(EoraPostgresConnection $db): string
    {
        return (string) $db->selectOne('select c.actor from ctx_api.context() c')->actor;
    }

    /** @return array<string, mixed> the lines and schedule lines of an order, for the audit trail */
    private function summary(EoraPostgresConnection $db, string $id): array
    {
        return ['lines' => array_map(static fn (stdClass $r) => (array) $r, $db->select(
            "select l.line_no, l.customer_po_no, l.customer_po_line, l.item_id, l.status,
                    coalesce(json_agg(json_build_object('no', s.schedule_no, 'date', s.requirement_date, 'qty', trim_scale(s.required_qty)::text, 'status', s.status) order by s.schedule_no)
                             filter (where s.id is not null), '[]')::text as schedules
               from sales_order_lines l left join delivery_schedule_lines s on s.so_line_id = l.id
              where l.sales_order_id = ? group by l.id order by l.line_no",
            [$id],
        ))];
    }

    /** @return numeric-string */
    private static function decimal(string $value): string
    {
        return is_numeric($value) ? $value : throw new LogicException('Not a quantity.');
    }

    private static function trimQty(string $qty): string
    {
        return str_contains($qty, '.') ? (rtrim(rtrim($qty, '0'), '.') ?: '0') : $qty;
    }
}
