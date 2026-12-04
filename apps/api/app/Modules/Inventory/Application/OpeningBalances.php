<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Application;

use App\Modules\Inventory\Contracts\PostingCommand;
use App\Modules\Inventory\Contracts\PostingLeg;
use App\Modules\Inventory\Contracts\PostingResult;
use App\Platform\Calendar\BusinessCalendar;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use DateTimeImmutable;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * Opening balance (doc 41, D-143): stock that is on the floor when a plant goes live, many lines in one request, asked
 * on screen or by Excel import. Stock moves only on approval, out of the plant's `V_OPENING` into each line's location;
 * a lot-controlled line gets a new lot then (origin OPENING, with the old lot number when given). Once an item has any
 * other posting at the plant, its stock is corrected by adjustment, never by another opening balance.
 *
 * A line is `itemId, locationId, qty, ownerCustomerId, oldLotNo, oldLotDate` (ids lower-case, empty values null).
 */
final class OpeningBalances
{
    /** Where each item type is put at go-live: purchased and semi-finished stock in a raw-material location, FG in the FG warehouse. */
    public const array LOCATION_TYPES = [
        'RAW' => 'RM_WAREHOUSE', 'CONSUMABLE' => 'RM_WAREHOUSE', 'SEMI_FINISHED' => 'RM_WAREHOUSE', 'FINISHED' => 'FG_WAREHOUSE',
    ];

    public function __construct(
        private readonly InventoryPostingService $postings,
        private readonly LotNumbers $lots,
        private readonly BusinessCalendar $calendar,
    ) {}

    /**
     * Today's production day at the plant (ADR-0012): before the production day starts (e.g. 06:00) it is still the
     * previous calendar day. The latest cut-over date an opening balance may have.
     */
    public function productionDay(EoraPostgresConnection $db, string $plant): string
    {
        return $this->calendar->resolve($db, $plant, new DateTimeImmutable((string) $db->selectOne('select now()::text as t')->t))->productionDate;
    }

    /**
     * Submits the request (D-060): every line checked, nothing posted. Throws a ValidationException keyed `lines.<n>.<field>`.
     *
     * @param  list<array{itemId: string, locationId: string, qty: string, ownerCustomerId: ?string, oldLotNo: ?string, oldLotDate: ?string}>  $lines
     * @return array{documentId: string, replayed: bool}
     */
    public function submit(EoraPostgresConnection $db, string $plant, string $key, ?string $effective, ?string $note, array $lines, string $hash): array
    {
        $opening = (string) ($db->selectOne("select id from locations where plant_id = ? and location_type = 'V_OPENING'", [$plant])
            ?? throw new DomainProblem(409, 'NO_OPENING_LOCATION', 'No opening location', 'This plant has no opening balance location.'))->id;
        $context = $this->context($db, $plant, $lines);
        $legs = [];
        foreach ($lines as $i => &$line) {
            $problems = $this->problems($line, $context);
            if ($problems !== []) {
                throw ValidationException::withMessages(array_combine(array_map(static fn (string $f) => "lines.{$i}.{$f}", array_keys($problems)), array_values($problems)));
            }
            // D-062: material that needs its incoming release is counted BLOCKED until it is released
            $line['stockStatus'] = (bool) $context['items'][$line['itemId']]->incoming_release_required ? 'BLOCKED' : 'UNRESTRICTED';
            $legs[] = new PostingLeg('OPENING_IN', $opening, $line['itemId'], null, $line['stockStatus'], '-'.$line['qty']);
            $legs[] = new PostingLeg('OPENING_IN', $line['locationId'], $line['itemId'], null, $line['stockStatus'], $line['qty']);
        }
        unset($line);
        $this->requireNoOtherPosting($db, $plant, $lines);

        return $this->postings->submit($db, new PostingCommand('OPENING_BALANCE', $plant, $key, $legs, effectiveDate: $effective, note: $note, requestHash: $hash),
            null, ['lines' => $lines]);
    }

    /** Approves (posts) a submitted request: the new lots are made now, by the approver. */
    public function approve(EoraPostgresConnection $db, string $id, string $key): PostingResult
    {
        $plant = (string) $db->selectOne('select plant_id from inventory_documents where id = ?', [$id])->plant_id;

        return $this->postings->approve($db, $id, $key, function (array $request, string $effective) use ($db, $plant): array {
            /** @var list<array{itemId: string, locationId: string, qty: string, stockStatus: string, ownerCustomerId: ?string, oldLotNo: ?string, oldLotDate: ?string}> $lines */
            $lines = $request['lines'];
            /** @var list<array<string, mixed>> $legs */
            $legs = $request['legs'];
            // the cut-over is checked again: the item may have moved since the request was made. The item rows are held
            // first (every posting reads its items FOR SHARE when it writes a leg), so a posting of the same item either
            // committed before this check sees it, or waits until this opening balance is posted
            $db->select('select id from items where id = any(?::uuid[]) order by id for no key update', ['{'.implode(',', array_values(array_unique(array_column($lines, 'itemId')))).'}']);
            $this->requireNoOtherPosting($db, $plant, $lines);
            // the lines are checked again against the items as they are now (held above): an item whose lot control,
            // release need, status or place changed since the request is refused, never posted under other terms (e.g.
            // customer material losing its owner because the item stopped being lot-controlled)
            $context = $this->context($db, $plant, $lines);
            foreach ($lines as $i => $line) {
                $problems = $this->problems($line, $context);
                $status = (bool) ($context['items'][$line['itemId']]->incoming_release_required ?? false) ? 'BLOCKED' : 'UNRESTRICTED';
                if ($problems === [] && $line['stockStatus'] !== $status) {
                    $problems['itemId'] = "{$context['items'][$line['itemId']]->code} changed its incoming release since the request.";
                }
                if ($problems !== []) {
                    $field = (string) array_key_first($problems);
                    throw ValidationException::withMessages(["lines.{$i}.{$field}" => 'Line '.($i + 1).' no longer fits: '.$problems[$field].' Reject the request and send it again.']);
                }
            }
            $items = $context['items'];
            $company = $db->selectOne('select c.id, c.code from plants p join companies c on c.id = p.company_id where p.id = ?', [$plant]);
            $owners = self::rows($db, 'select id, code from customers where id = any(?::uuid[])', array_column($lines, 'ownerCustomerId'));
            foreach ($lines as $i => $line) {
                if (! (bool) ($items[$line['itemId']]->lot_controlled ?? false)) {
                    continue;
                }
                $owner = $line['ownerCustomerId'];
                $lot = (string) $db->selectOne(
                    "insert into lots (tenant_id, item_id, lot_no, supplier_lot_no, origin, properties, owner_customer_id, owner_company_id)
                     values ((select c.tenant from ctx_api.context() c), ?, ?, ?, 'OPENING', ?::jsonb, ?, ?) returning id",
                    [$line['itemId'], $this->lots->daily($db, 'OB', $owner === null ? (string) $company->code : (string) $owners[$owner]->code, $effective),
                        $line['oldLotNo'], json_encode($line['oldLotDate'] === null ? new stdClass : ['oldLotDate' => $line['oldLotDate']], JSON_THROW_ON_ERROR),
                        $owner, $owner === null ? $company->id : null],
                )->id;
                $legs[2 * $i]['lotId'] = $lot;
                $legs[2 * $i + 1]['lotId'] = $lot;
            }

            return $legs;
        });
    }

    /**
     * What the lines refer to, read once: items, the plant's active locations, active customers.
     *
     * @param  list<array{itemId: ?string, locationId: ?string, ownerCustomerId: ?string}>  $lines
     * @return array{items: array<string, stdClass>, places: array<string, stdClass>, customers: array<string, stdClass>}
     */
    public function context(EoraPostgresConnection $db, string $plant, array $lines): array
    {
        return [
            'items' => self::rows($db, 'select i.id, i.code, i.status, i.item_type, i.lot_controlled, i.incoming_release_required, u.code as uom, u.decimals
                                         from items i join uoms u on u.id = i.base_uom_id where i.id = any(?::uuid[])', array_column($lines, 'itemId')),
            'places' => self::rows($db, "select id, location_type from locations where id = any(?::uuid[]) and plant_id = ? and status = 'ACTIVE'",
                array_column($lines, 'locationId'), [$plant]),
            'customers' => self::rows($db, "select id from customers where id = any(?::uuid[]) and status = 'ACTIVE'", array_column($lines, 'ownerCustomerId')),
        ];
    }

    /**
     * Problems of one line (field => message; empty = fine), against what `context()` read.
     *
     * @param  array{itemId: ?string, locationId: ?string, qty: string, ownerCustomerId: ?string, oldLotNo: ?string, oldLotDate: ?string}  $line
     * @param  array{items: array<string, stdClass>, places: array<string, stdClass>, customers: array<string, stdClass>}  $context
     * @return array<string, string>
     */
    public function problems(array $line, array $context): array
    {
        $item = $context['items'][(string) $line['itemId']] ?? null;
        if ($item === null) {
            return ['itemId' => 'Unknown item.'];
        }
        if ($item->status !== 'ACTIVE') {
            return ['itemId' => "{$item->code} is not active."];
        }
        $wanted = self::LOCATION_TYPES[$item->item_type] ?? null;
        if ($wanted === null) {
            return ['itemId' => "{$item->code} cannot be held in stock."];
        }
        $problems = [];
        if (($context['places'][(string) $line['locationId']]->location_type ?? null) !== $wanted) {
            $problems['locationId'] = $wanted === 'FG_WAREHOUSE'
                ? "Put {$item->code} in an active FG warehouse location of this plant."
                : "Put {$item->code} in an active raw-material location of this plant.";
        }
        $dot = strpos($line['qty'], '.');
        $decimals = $dot === false ? 0 : strlen(rtrim(substr($line['qty'], $dot + 1), '0'));
        if ($decimals > (int) $item->decimals) {
            $problems['qty'] = (int) $item->decimals === 0 ? "Enter a whole number of {$item->uom}." : "Enter {$item->uom} with at most {$item->decimals} decimals.";
        }
        if (! (bool) $item->lot_controlled) {
            foreach (['ownerCustomerId' => 'Customer material needs a lot-tracked item. Choose Company or another item.',
                'oldLotNo' => "{$item->code} is not tracked by lot. Leave the old lot number empty.",
                'oldLotDate' => "{$item->code} is not tracked by lot. Leave the old lot date empty."] as $field => $message) {
                if ($line[$field] !== null) {
                    $problems[$field] = $message;
                }
            }
        } elseif ($line['ownerCustomerId'] !== null && ! isset($context['customers'][$line['ownerCustomerId']])) {
            $problems['ownerCustomerId'] = 'Choose an active customer as material owner.';
        }

        return $problems;
    }

    /**
     * D-143 cut-over: the first item of the lines that has any posting at the plant other than an opening balance (or the
     * reversal of one), with its message; null when there is none.
     *
     * @param  list<array{itemId: string}>  $lines
     * @return array{index: int, message: string}|null
     */
    public function moved(EoraPostgresConnection $db, string $plant, array $lines): ?array
    {
        $ids = array_values(array_unique(array_column($lines, 'itemId')));
        $moved = $db->selectOne(
            "select i.id, i.code from items i
              where i.id = any(?::uuid[]) and exists (
                select 1 from inventory_movements m join inventory_documents d on d.id = m.document_id
                 where m.plant_id = ? and m.item_id = i.id and d.doc_type <> 'OPENING_BALANCE'
                   and not (d.doc_type = 'REVERSAL' and exists (select 1 from inventory_documents o where o.id = d.reverses_document_id and o.doc_type = 'OPENING_BALANCE')))
              order by i.code limit 1",
            ['{'.implode(',', $ids).'}', $plant],
        );

        return $moved === null ? null : [
            'index' => (int) array_search((string) $moved->id, array_column($lines, 'itemId'), true),
            'message' => "{$moved->code} already has stock postings at this plant. Correct its stock with an adjustment.",
        ];
    }

    /** @param  list<array{itemId: string}>  $lines */
    private function requireNoOtherPosting(EoraPostgresConnection $db, string $plant, array $lines): void
    {
        $moved = $this->moved($db, $plant, $lines);
        if ($moved !== null) {
            throw ValidationException::withMessages(["lines.{$moved['index']}.itemId" => $moved['message']]);
        }
    }

    /**
     * Rows by id for the given ids (an empty list asks nothing).
     *
     * @param  array<array-key, ?string>  $ids
     * @param  list<string>  $more  further bindings after the ids
     * @return array<string, stdClass>
     */
    private static function rows(EoraPostgresConnection $db, string $sql, array $ids, array $more = []): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (?string $id) => $id !== null && $id !== '')));
        if ($ids === []) {
            return [];
        }
        $rows = [];
        foreach ($db->select($sql, ['{'.implode(',', $ids).'}', ...$more]) as $row) {
            $rows[(string) $row->id] = $row;
        }

        return $rows;
    }
}
