<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http;

use App\Modules\Inventory\Application\InventoryPostingService;
use App\Modules\Inventory\Application\OpeningBalances;
use App\Platform\Access\Authorizer;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Opening balance (doc 41, D-143): stock that is on the floor when a plant goes live, many lines in one request. Inventory
 * control asks, a second person approves; only then does stock move (OpeningBalances).
 */
final class OpeningBalanceController
{
    use PostingRequests;

    public const int MAX_LINES = 500;

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly InventoryPostingService $postings,
        private readonly OpeningBalances $openings,
    ) {}

    /**
     * Ask for an opening balance (Idempotency-Key header required). 201 with the submitted request, 200 when the same
     * request was submitted before under the key, 409 when the key was used for another request.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plantId' => ['required', 'uuid'],
            'effectiveDate' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:'.self::MAX_LINES],
            'lines.*.itemId' => ['required', 'uuid'],
            'lines.*.locationId' => ['required', 'uuid'],
            'lines.*.qty' => ['required', 'string', 'regex:'.ReceiptController::QTY],
            'lines.*.ownerCustomerId' => ['nullable', 'uuid'],
            'lines.*.oldLotNo' => ['nullable', 'string', 'max:60'],
            'lines.*.oldLotDate' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $key = $this->key($request);
        $db = $this->db();
        $plant = $this->plant($db, $data['plantId'], 'inventory.opening.create');
        $note = self::optionalText($data['note'] ?? null);
        $effective = $data['effectiveDate'] ?? null;
        $lines = array_map(static fn (array $l) => [
            'itemId' => strtolower($l['itemId']),
            'locationId' => strtolower($l['locationId']),
            'qty' => (string) $l['qty'],
            'ownerCustomerId' => isset($l['ownerCustomerId']) ? strtolower($l['ownerCustomerId']) : null,
            'oldLotNo' => self::optionalText($l['oldLotNo'] ?? null),
            'oldLotDate' => $l['oldLotDate'] ?? null,
        ], array_values($data['lines']));
        $hash = hash('sha256', json_encode(['OPENING_BALANCE', $plant, $effective, $note, $lines], JSON_THROW_ON_ERROR));
        // a retried request answers with the request it submitted, whatever stock or master data did since
        $previous = $this->postings->requested($db, $key, 'OPENING_BALANCE', $hash);
        if ($previous !== null) {
            return response()->json(['data' => ['documentId' => $previous, 'replayed' => true, 'status' => 'SUBMITTED']]);
        }
        $result = $this->openings->submit($db, $plant, $key, $effective, $note, $lines, $hash);

        return response()->json(['data' => $result + ['status' => 'SUBMITTED']], $result['replayed'] ? 200 : 201);
    }

    /**
     * Today's production day at the plant (ADR-0012): the latest cut-over date an opening balance may have. Before the
     * production day starts (e.g. 06:00) it is still the previous calendar day.
     */
    public function day(Request $request): JsonResponse
    {
        $data = $request->validate(['plantId' => ['required', 'uuid']]);
        $db = $this->db();
        $plant = $this->plant($db, $data['plantId'], 'inventory.opening.create');

        return response()->json(['data' => ['plantId' => $plant, 'productionDate' => $this->openings->productionDay($db, $plant)]]);
    }

    /**
     * Approve a submitted opening balance (Idempotency-Key header required): the new lots are made and the stock posted
     * now, by the approver, never by its requester. 201 when posted, 200 when this key already posted it.
     */
    public function approve(Request $request, string $openingBalance): JsonResponse
    {
        $key = $this->key($request);
        $db = $this->db();

        return $this->answer($db, $this->openings->approve($db, $this->decided($db, $openingBalance), $key));
    }

    /** Reject a submitted opening balance with the reason; nothing moves. 204, also when it was already rejected. */
    public function reject(Request $request, string $openingBalance): Response
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $db = $this->db();
        $this->postings->reject($db, $this->decided($db, $openingBalance), trim($data['reason']));

        return response()->noContent();
    }

    /** The opening balance request, when the actor approves opening balances in its plant (404 for anything else). */
    private function decided(EoraPostgresConnection $db, string $id): string
    {
        $id = strtolower($id);
        $doc = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id) === 1
            ? $db->selectOne("select plant_id from inventory_documents where id = ? and doc_type = 'OPENING_BALANCE'", [$id])
            : null;
        if ($doc === null) {
            throw new DomainProblem(404, 'NOT_FOUND', 'Not found');
        }
        $this->plant($db, (string) $doc->plant_id, 'inventory.opening.approve');

        return $id;
    }
}
