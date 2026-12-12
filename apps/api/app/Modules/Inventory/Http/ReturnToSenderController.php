<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http;

use App\Modules\Inventory\Application\InventoryPostingService;
use App\Modules\Inventory\Contracts\PostingCommand;
use App\Modules\Inventory\Contracts\PostingLeg;
use App\Platform\Access\Authorizer;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * Return to sender (A10 PR-4, doc 45 §3.5, D-152 R-6): defective raw material at a raw-material location goes back to who
 * it came from. The lot decides where: a customer's lot to the customer that owns it, any other to the supplier of its
 * receipt. Asked by the materials PIC, one stock line per request; posted or rejected by a second person (inventory
 * control). Nothing moves before approval; the stock is checked again then. The replacement arrives as a new receipt.
 */
final class ReturnToSenderController
{
    use PostingRequests;

    /** R-7: the fixed reasons of doc 45; OTHER needs a note that explains it. */
    public const array REASONS = ['RUST', 'DENT', 'DIMENSION', 'SURFACE', 'WRONG_ITEM', 'QTY_DIFF', 'OTHER'];

    public const array STATUSES = ['UNRESTRICTED', 'BLOCKED'];

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly InventoryPostingService $postings,
    ) {}

    /**
     * Who a stock line goes back to: the customer that owns its lot, or the supplier of the lot's receipt. `to` is null when
     * EORA holds no receipt of it (opening balance, or an item without lots): the request then names the supplier.
     */
    public function origin(Request $request): JsonResponse
    {
        $data = $request->validate(['stockLineId' => ['required', 'uuid']]);
        $db = $this->db();
        $line = $this->line($db, $data['stockLineId']);

        return response()->json(['data' => $this->sender($db, $line)]);
    }

    /**
     * Ask to send a quantity of one stock line back (Idempotency-Key header required). 201 with the submitted request, 200
     * when the same request was submitted before under the key, 409 when the key was used for another request.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'stockLineId' => ['required', 'uuid'],
            'qty' => ['required', 'string', 'regex:'.ReceiptController::QTY],
            'reasonCode' => ['required', Rule::in(ReturnToSenderController::REASONS)],
            'note' => ['nullable', 'string', 'max:500'],
            // only for stock EORA holds no receipt of
            'supplierId' => ['nullable', 'uuid'],
        ]);
        $key = $this->key($request);
        $db = $this->db();
        $line = $this->line($db, $data['stockLineId']);
        $note = self::optionalText($data['note'] ?? null);
        if ($data['reasonCode'] === 'OTHER' && mb_strlen((string) $note) < 3) {
            throw ValidationException::withMessages(['note' => 'Explain it when the reason is Other.']);
        }
        $supplier = isset($data['supplierId']) ? strtolower($data['supplierId']) : null;
        $hash = hash('sha256', json_encode(['RETURN_TO_SENDER', $line->id, $data['qty'], $data['reasonCode'], $note, $supplier], JSON_THROW_ON_ERROR));
        // a retried request answers with the request it submitted, whatever the stock or master data did since
        $previous = $this->postings->requested($db, $key, 'RETURN_TO_SENDER', $hash);
        if ($previous !== null) {
            return response()->json(['data' => ['documentId' => $previous, 'replayed' => true, 'status' => 'SUBMITTED']]);
        }
        self::requireUnitPrecision($data['qty'], $line, 'qty');
        $sender = $this->sender($db, $line);
        $to = $sender['to'];
        if ($to !== null && $supplier !== null && ($to['kind'] !== 'supplier' || $to['id'] !== $supplier)) {
            throw ValidationException::withMessages(['supplierId' => "This lot goes back to {$to['code']}."]);
        }
        if ($to === null) {
            $active = $supplier === null ? null : $db->selectOne("select id from suppliers where id = ? and status = 'ACTIVE'", [$supplier]);
            $to = $active !== null ? ['kind' => 'supplier', 'id' => (string) $active->id]
                : throw ValidationException::withMessages(['supplierId' => 'EORA has no receipt of this stock: choose the active supplier it goes back to.']);
        }
        // checked again at approval; asked now so a request for stock that is not there is not left to the approver
        $qty = (string) $data['qty'];
        if (! is_numeric($qty) || ! is_numeric($line->qty) || bccomp((string) $line->qty, $qty, 6) < 0) {
            throw ValidationException::withMessages(['qty' => "Only {$line->qty} {$line->uom} is on hand there."]);
        }
        $outside = (string) ($db->selectOne("select id from locations where plant_id = ? and location_type = 'V_SUPPLIER'", [$line->plant_id])
            ?? throw new DomainProblem(409, 'NO_SUPPLIER_LOCATION', 'No supplier location', 'This plant has no supplier location.'))->id;
        $lot = $line->lot_id === null ? null : (string) $line->lot_id;
        $result = $this->postings->submit($db, new PostingCommand('RETURN_TO_SENDER', (string) $line->plant_id, $key, [
            new PostingLeg('RETURN_TO_SENDER', (string) $line->location_id, (string) $line->item_id, $lot, (string) $line->stock_status, '-'.$qty),
            new PostingLeg('RETURN_TO_SENDER', $outside, (string) $line->item_id, $lot, (string) $line->stock_status, $qty),
        ], note: $note, sourceType: $to['kind'], sourceId: $to['id'], requestHash: $hash), $data['reasonCode'], ['receiptDocNo' => $sender['receiptDocNo']]);

        return response()->json(['data' => $result + ['status' => 'SUBMITTED']], $result['replayed'] ? 200 : 201);
    }

    /**
     * Approve a submitted return (Idempotency-Key header required): it is posted now, by the approver, never by its
     * requester. 201 when posted, 200 when this key already posted it.
     */
    public function approve(Request $request, string $return): JsonResponse
    {
        $key = $this->key($request);
        $db = $this->db();

        return $this->answer($db, $this->postings->approve($db, $this->decided($db, $return), $key));
    }

    /** Reject a submitted return with the reason; nothing moves. 204, also when it was already rejected. */
    public function reject(Request $request, string $return): Response
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $db = $this->db();
        $this->postings->reject($db, $this->decided($db, $return), trim($data['reason']));

        return response()->noContent();
    }

    /** The raw-material stock line, when the actor may ask to return stock of its plant. */
    private function line(EoraPostgresConnection $db, string $id): stdClass
    {
        $this->authorizer->requireAnywhere($db, 'materials.return_to_sender.create');
        $line = $db->selectOne(
            'select b.id, b.plant_id, b.location_id, b.item_id, b.lot_id, b.stock_status, trim_scale(b.qty)::text as qty, l.location_type, i.item_type, u.code as uom, u.decimals
               from stock_balances b join locations l on l.id = b.location_id join items i on i.id = b.item_id join uoms u on u.id = i.base_uom_id where b.id = ?',
            [strtolower($id)],
        ) ?? throw ValidationException::withMessages(['stockLineId' => 'Unknown stock line.']);
        $this->plant($db, (string) $line->plant_id, 'materials.return_to_sender.create');
        if ($line->location_type !== 'RM_WAREHOUSE' || ! in_array($line->stock_status, self::STATUSES, true) || ! in_array($line->item_type, ['RAW', 'CONSUMABLE'], true)) {
            throw ValidationException::withMessages(['stockLineId' => 'Choose raw material at a raw-material location. Material at production is returned to the warehouse first.']);
        }

        return $line;
    }

    /**
     * Doc 45 §3.5: the lot decides who it goes back to. A split lot follows the lot it was cut from.
     *
     * @return array{to: array{kind: 'supplier'|'customer', id: string, code: string, name: string}|null, receiptDocNo: ?string}
     */
    private function sender(EoraPostgresConnection $db, stdClass $line): array
    {
        $lot = $line->lot_id === null ? null : $db->selectOne(
            "with recursive line (id, parent_lot_id, origin) as (
                 select id, parent_lot_id, origin from lots where id = ?
                 union select p.id, p.parent_lot_id, p.origin from line join lots p on p.id = line.parent_lot_id)
             select r.origin, c.id as customer_id, c.code as customer_code, c.name as customer_name, rc.doc_no, s.id as supplier_id, s.code as supplier_code, s.name as supplier_name
               from line r join lots l on l.id = ? left join customers c on c.id = l.owner_customer_id
               left join lateral (select d.doc_no, d.source_id from inventory_movements m join inventory_documents d on d.id = m.document_id and d.doc_type = 'RM_RECEIPT' and d.status = 'POSTED'
                                   where m.lot_id = r.id limit 1) rc on true
               left join suppliers s on s.id = rc.source_id
              where r.parent_lot_id is null",
            [$line->lot_id, $line->lot_id],
        );
        if ($lot?->origin === 'OUTPUT') {
            throw ValidationException::withMessages(['stockLineId' => 'This lot was made here: it has no sender.']);
        }
        $receipt = $lot?->doc_no === null ? null : (string) $lot->doc_no;

        return ['to' => match (true) {
            $lot?->customer_id !== null => ['kind' => 'customer', 'id' => (string) $lot->customer_id, 'code' => (string) $lot->customer_code, 'name' => (string) $lot->customer_name],
            $lot?->supplier_id !== null => ['kind' => 'supplier', 'id' => (string) $lot->supplier_id, 'code' => (string) $lot->supplier_code, 'name' => (string) $lot->supplier_name],
            default => null,
        }, 'receiptDocNo' => $receipt];
    }

    /** The request, when the actor decides returns in its plant (404 for anything else). */
    private function decided(EoraPostgresConnection $db, string $id): string
    {
        $id = strtolower($id);
        $doc = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id) === 1
            ? $db->selectOne("select plant_id from inventory_documents where id = ? and doc_type = 'RETURN_TO_SENDER'", [$id])
            : null;
        if ($doc === null) {
            throw new DomainProblem(404, 'NOT_FOUND', 'Not found');
        }
        $this->plant($db, (string) $doc->plant_id, 'materials.return_to_sender.approve');

        return $id;
    }
}
