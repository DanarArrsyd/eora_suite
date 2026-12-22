<?php

declare(strict_types=1);

namespace App\Modules\Quality\Http;

use App\Modules\Inventory\Application\InventoryPostingService;
use App\Modules\Inventory\Application\NgPlaces;
use App\Modules\Inventory\Application\StockOrigins;
use App\Modules\Inventory\Contracts\PostingCommand;
use App\Modules\Inventory\Contracts\PostingLeg;
use App\Modules\Inventory\Http\PostingRequests;
use App\Modules\Inventory\Http\ReceiptController;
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
 * Pull FG back to repair (A17 PR-2, doc 54 W-11, D-165): finished goods found damaged in the FG warehouse go to the repair
 * area as REWORK, then through a rework order and the final QC again. An inspector asks for part or all of one stock line
 * with the reason; a quality supervisor (never who asked) posts or rejects it. The request reserves nothing: the stock not
 * allocated to demand is checked when asked and again, locked, when approved. Allocated goods are released first, picked
 * goods put back first. Undone by an approved reversal, after its rework order.
 */
final class FgRecallController
{
    use PostingRequests;

    private const string CREATE = 'quality.fg_recall.create';

    private const string APPROVE = 'quality.fg_recall.approve';

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly InventoryPostingService $postings,
    ) {}

    /**
     * Ask to pull a quantity of one FG stock line back to repair (Idempotency-Key header required). 201 with the submitted
     * request, 200 when the same request was submitted before under the key, 409 when the key was used for another request.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'stockLineId' => ['required', 'uuid'],
            'qty' => ['required', 'string', 'regex:'.ReceiptController::QTY],
            'reasonCode' => ['required', Rule::in(QualityController::REASONS)],
            'note' => ['nullable', 'string', 'max:500'],
            // the repair area; the plant's first one when omitted (W-2)
            'reworkLocationId' => ['nullable', 'uuid'],
        ]);
        $key = $this->key($request);
        $db = $this->db();
        $line = $this->line($db, $data['stockLineId']);
        $note = self::optionalText($data['note'] ?? null);
        if ($data['reasonCode'] === 'OTHER' && mb_strlen((string) $note) < 3) {
            throw ValidationException::withMessages(['note' => 'Explain it when the reason is Other.']);
        }
        $to = isset($data['reworkLocationId']) ? strtolower($data['reworkLocationId']) : null;
        $hash = hash('sha256', json_encode(['FG_RECALL', $line->id, $data['qty'], $data['reasonCode'], $note, $to], JSON_THROW_ON_ERROR));
        // a retried request answers with the request it submitted, whatever the stock did since
        $previous = $this->postings->requested($db, $key, 'FG_RECALL', $hash);
        if ($previous !== null) {
            return response()->json(['data' => ['documentId' => $previous, 'replayed' => true, 'status' => 'SUBMITTED']]);
        }
        if ($line->location_type !== 'FG_WAREHOUSE' || $line->stock_status !== 'UNRESTRICTED' || $line->item_type !== 'FINISHED') {
            throw ValidationException::withMessages(['stockLineId' => $line->location_type === 'STAGING'
                ? 'These goods are picked for a delivery: put them back to the FG warehouse first.'
                : 'Choose unrestricted finished goods in the FG warehouse.']);
        }
        self::requireUnitPrecision($data['qty'], $line, 'qty');
        $qty = (string) $data['qty'];
        if (! is_numeric($qty) || bccomp(StockOrigins::num($line->available), $qty, 6) < 0) {
            throw ValidationException::withMessages(['qty' => "Only {$line->available} {$line->uom} there is not allocated to a delivery."]);
        }
        $lot = $line->lot_id === null ? null : (string) $line->lot_id;
        try {
            $repair = NgPlaces::rework($db, (string) $line->plant_id, $to, null);
        } catch (ValidationException) {
            // this request has one place field, whichever area is missing
            throw ValidationException::withMessages(['reworkLocationId' => 'Choose an active NG_AREA location of this plant.']);
        }
        $result = $this->postings->submit($db, new PostingCommand('FG_RECALL', (string) $line->plant_id, $key, [
            new PostingLeg('FG_RECALL', (string) $line->location_id, (string) $line->item_id, $lot, 'UNRESTRICTED', '-'.$qty),
            new PostingLeg('FG_RECALL', $repair, (string) $line->item_id, $lot, 'REWORK', $qty),
        ], note: $note, requestHash: $hash), $data['reasonCode']);

        return response()->json(['data' => $result + ['status' => 'SUBMITTED']], $result['replayed'] ? 200 : 201);
    }

    /**
     * Approve a submitted recall (Idempotency-Key header required): it is posted now, by the approver, never by its
     * requester. 201 when posted, 200 when this key already posted it, 409 when the goods left or were allocated since.
     */
    public function approve(Request $request, string $recall): JsonResponse
    {
        $key = $this->key($request);
        $db = $this->db();

        return $this->answer($db, $this->postings->approve($db, $this->decided($db, $recall), $key));
    }

    /** Reject a submitted recall with the reason; nothing moves. 204, also when it was already rejected. */
    public function reject(Request $request, string $recall): Response
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $db = $this->db();
        $this->postings->reject($db, $this->decided($db, $recall), trim($data['reason']));

        return response()->noContent();
    }

    /** The stock line with what of it is not allocated, when the actor may ask in its plant. */
    private function line(EoraPostgresConnection $db, string $id): stdClass
    {
        $this->authorizer->requireAnywhere($db, self::CREATE);
        $line = $db->selectOne(
            "select b.id, b.plant_id, b.location_id, b.item_id, b.lot_id, b.stock_status, l.location_type, i.item_type, u.code as uom, u.decimals,
                    trim_scale(b.qty - coalesce((select sum(a.qty) from stock_allocations a where a.balance_id = b.id and a.status = 'ACTIVE'), 0))::text as available
               from stock_balances b join locations l on l.id = b.location_id join items i on i.id = b.item_id join uoms u on u.id = i.base_uom_id where b.id = ?",
            [strtolower($id)],
        ) ?? throw ValidationException::withMessages(['stockLineId' => 'Unknown stock line.']);
        $this->plant($db, (string) $line->plant_id, self::CREATE);

        return $line;
    }

    /** The request, when the actor decides recalls in its plant (404 for anything else). */
    private function decided(EoraPostgresConnection $db, string $id): string
    {
        $id = strtolower($id);
        $doc = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id) === 1
            ? $db->selectOne("select plant_id from inventory_documents where id = ? and doc_type = 'FG_RECALL'", [$id])
            : null;
        if ($doc === null) {
            throw new DomainProblem(404, 'NOT_FOUND', 'Not found');
        }
        $this->plant($db, (string) $doc->plant_id, self::APPROVE);

        return $id;
    }
}
