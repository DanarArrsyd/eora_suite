<?php

declare(strict_types=1);

namespace App\Modules\Quality\Http;

use App\Modules\Inventory\Application\InventoryPostingService;
use App\Modules\Inventory\Application\NgPlaces;
use App\Modules\Inventory\Application\ReleaseToFg;
use App\Modules\Inventory\Application\StockOrigins;
use App\Modules\Inventory\Contracts\PostingCommand;
use App\Modules\Inventory\Contracts\PostingLeg;
use App\Modules\Inventory\Contracts\PostingResult;
use App\Modules\Inventory\Http\ReceiptController;
use App\Platform\Access\Authorizer;
use App\Platform\Access\Scope;
use App\Platform\Access\SelfApproval;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Messages\Message;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;

/**
 * Quality → disposition of output waiting for inspection (doc 33 §1.5, D-113, doc 04 row 9, BR-QC-01..03).
 *
 * - Disposition (`quality.inspection.post`, Idempotency-Key): part or all of one lot waiting at the QC area is released
 *   (QC area QC_RELEASED), held (QC area HOLD), sent to rework (NG area REWORK) or rejected (NG area REJECTED); hold,
 *   rework and reject give a reason code (OTHER with a note); the rest keeps waiting. A HOLD quantity may be rejected or
 *   sent to rework (D-165, doc 54 W-6). Never by who reported that lot's output (SoD-01); who posted a repair of the lot
 *   does not release it (W-7).
 * - Release out of policy (`quality.inspection.submit`): releasing a HOLD quantity, a REJECTED one back to released, or
 *   goods back from the customer after their repair (W-6), is asked with the reason and decided by a second person (`quality.disposition_release.approve`, QCS).
 * - Released finished goods become FG stock at once in a plant that switched it on (D-171, ReleaseToFg), else they wait for
 *   the FG receipt.
 */
final class QualityController
{
    public const array OUTCOMES = ['RELEASE', 'HOLD', 'REWORK', 'REJECT'];

    /** D-113 (tenant configuration later); OTHER needs a note. */
    public const array REASONS = ['DIMENSION', 'VISUAL', 'BURR', 'CRACK', 'MATERIAL', 'OTHER'];

    private const array CODE = ['RELEASE' => 'QC_RELEASE', 'HOLD' => 'QC_HOLD', 'REWORK' => 'QC_REWORK', 'REJECT' => 'QC_REJECT'];

    private const array STATUS = ['RELEASE' => 'QC_RELEASED', 'HOLD' => 'HOLD', 'REWORK' => 'REWORK', 'REJECT' => 'REJECTED'];

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly InventoryPostingService $postings,
        private readonly SelfApproval $selfApproval,
        private readonly ReleaseToFg $toFg,
    ) {}

    /**
     * Decide part or all of one stock line waiting at the QC area (Idempotency-Key header required). 201 when posted, 200
     * when the same request was posted before under the key, 409 when the key was used for another request.
     */
    public function dispose(Request $request): JsonResponse
    {
        $data = $request->validate([
            'stockLineId' => ['required', 'uuid'],
            'lines' => ['required', 'array', 'min:1', 'max:4'],
            'lines.*.outcome' => ['required', Rule::in(QualityController::OUTCOMES)],
            'lines.*.qty' => ['required', 'string', 'regex:'.ReceiptController::QTY],
            'lines.*.reasonCode' => ['nullable', Rule::in(QualityController::REASONS)],
            // an outcome's note: 3 to 500 characters, or none
            'lines.*.note' => ['nullable', 'string', 'min:3', 'max:500'],
            // W-2: Reject goes to the NG area, Rework to the repair area
            'ngLocationId' => ['nullable', 'uuid'],
            'reworkLocationId' => ['nullable', 'uuid'],
            'semiFinishedLocationId' => ['nullable', 'uuid'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $key = $this->key($request);
        $db = $this->db();
        $line = $this->stockLine($db, $data['stockLineId'], 'quality.inspection.post');
        $hash = hash('sha256', json_encode(['QC_DISPOSITION', $line->id, $data], JSON_THROW_ON_ERROR));
        // a retried request answers with what it posted, whatever the stock did since
        $previous = $this->postings->claim($db, $key, $hash);
        if ($previous !== null) {
            return $this->posted($db, $previous);
        }

        if ($line->location_type !== 'QC_AREA' || ! in_array($line->stock_status, ['PENDING_QC', 'HOLD'], true)) {
            throw ValidationException::withMessages(['stockLineId' => Message::of('qc.lot')]);
        }
        $release = in_array('RELEASE', array_column($data['lines'], 'outcome'), true);
        $own = $this->requireNotReporter($db, $line, $release);
        $seen = [];
        $legs = [];
        foreach (array_values($data['lines']) as $i => $l) {
            $outcome = (string) $l['outcome'];
            if (isset($seen[$outcome])) {
                throw ValidationException::withMessages(["lines.{$i}.outcome" => Message::of('qc.outcomeOnce')]);
            }
            $seen[$outcome] = true;
            // BR-QC-02, D-165 W-6: from HOLD reject or rework in policy; its release is asked of a second person
            if ($line->stock_status === 'HOLD' && ! in_array($outcome, ['REJECT', 'REWORK'], true)) {
                throw ValidationException::withMessages(["lines.{$i}.outcome" => Message::of('qc.onHold')]);
            }
            $this->precision($l['qty'], $line, "lines.{$i}.qty");
            $reason = $l['reasonCode'] ?? null;
            $note = self::text($l['note'] ?? null);
            if ($outcome === 'RELEASE' && $reason !== null) {
                throw ValidationException::withMessages(["lines.{$i}.reasonCode" => Message::of('qc.releaseNoReason')]);
            }
            if ($outcome !== 'RELEASE' && $reason === null) {
                throw ValidationException::withMessages(["lines.{$i}.reasonCode" => Message::of('reason.choose')]);
            }
            if ($reason === 'OTHER' && mb_strlen((string) $note) < 3) {
                throw ValidationException::withMessages(["lines.{$i}.note" => Message::of('reason.explainOther')]);
            }
            $to = (string) $line->location_id;
            $status = self::STATUS[$outcome];
            if ($outcome === 'RELEASE' && $line->item_type === 'SEMI_FINISHED') {
                $to = $this->semiFinishedDestination($db, (string) $line->plant_id, $data['semiFinishedLocationId'] ?? null);
                $status = 'UNRESTRICTED';
            }
            if ($outcome === 'REWORK') {
                $to = NgPlaces::rework($db, (string) $line->plant_id, $data['reworkLocationId'] ?? null, $data['ngLocationId'] ?? null);
            } elseif ($outcome === 'REJECT') {
                $to = NgPlaces::reject($db, (string) $line->plant_id, $data['ngLocationId'] ?? null);
            }
            $code = self::CODE[$outcome];
            $legs[] = new PostingLeg($code, (string) $line->location_id, (string) $line->item_id, $line->lot_id, (string) $line->stock_status, '-'.$l['qty']);
            $legs[] = new PostingLeg($code, $to, (string) $line->item_id, $line->lot_id, $status, $l['qty'], reasonCode: $reason, reasonNote: $note);
        }

        $origin = $this->origin($db, $line, array_reduce($data['lines'], static fn (string $sum, array $l) => bcadd($sum, self::num((string) $l['qty']), 6), '0'));
        if ($release && $origin === StockOrigins::RETURNED) {
            throw ValidationException::withMessages(['stockLineId' => Message::of('qc.returnedGoods')]);
        }

        $result = $this->postings->post($db, new PostingCommand('QC_DISPOSITION', (string) $line->plant_id, $key, $legs,
            note: self::text($data['note'] ?? null), requestHash: $hash), StockOrigins::mark($db, $origin));
        $this->noteOwn($db, $own, $result);

        return $this->posted($db, $result);
    }

    /**
     * The origin of the goods this decision takes from its stock line (R-10; doc 54 W-4): back from the customer, back from
     * repair, or null for production goods. More than is left of an origin at once is refused.
     *
     * @param  numeric-string  $qty
     */
    private function origin(EoraPostgresConnection $db, stdClass $line, string $qty): ?string
    {
        return StockOrigins::of($db, (string) $line->location_id, (string) $line->item_id, $line->lot_id, (string) $line->stock_status, $qty, (string) $line->uom, 'stockLineId', 'Decide');
    }

    /**
     * What of a stock line in quality is still to handle, by origin (doc 54 W-4, W-6): goods back from the customer, repaired
     * goods and production goods, each handled on its own, in that order. What a release request asks for, or an open rework
     * order (REWORK stock), is no longer to handle.
     */
    public function origins(string $line): JsonResponse
    {
        $db = $this->db();
        $this->authorizer->requireAnywhere($db, 'quality.inspection.view');
        $row = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', strtolower($line)) === 1 ? $db->selectOne(
            "select b.plant_id, pl.company_id, b.location_id, b.item_id, b.lot_id, b.stock_status,
                    pl.qc_ok_to_fg and exists (select 1 from items i where i.id = b.item_id and i.item_type = 'FINISHED') as to_fg
               from stock_balances b join locations l on l.id = b.location_id and l.location_type in ('QC_AREA', 'NG_AREA') join plants pl on pl.id = b.plant_id
              where b.id = ? and b.qty > 0 and b.stock_status in ('PENDING_QC', 'HOLD', 'REWORK', 'REJECTED')",
            [strtolower($line)],
        ) : null;
        if ($row === null) {
            throw new DomainProblem(404, 'NOT_FOUND', 'Not found');
        }
        $this->authorizer->authorize($db, 'quality.inspection.view', Scope::plant((string) $row->plant_id, (string) $row->company_id));
        $left = $row->stock_status === 'REWORK'
            ? $db->selectOne("select trim_scale(eora_rework_free(s.l, s.i, s.b, true))::text as returned, '0' as repaired, trim_scale(eora_rework_free(s.l, s.i, s.b, false))::text as production
                                from (select ?::uuid as l, ?::uuid as i, ?::uuid as b) s", [$row->location_id, $row->item_id, $row->lot_id])
            : StockOrigins::left($db, (string) $row->location_id, (string) $row->item_id, $row->lot_id, (string) $row->stock_status);
        $qty = static fn (mixed $q): string => bccomp(StockOrigins::num($q), '0', 6) > 0 ? StockOrigins::num($q) : '0';

        return response()->json(['data' => ['customerReturnQty' => $qty($left->returned), 'repairedQty' => $qty($left->repaired), 'productionQty' => $qty($left->production),
            // D-171: what is released here becomes FG stock at once
            'releaseToFg' => (bool) $row->to_fg]]);
    }

    /**
     * Ask for a release out of policy (Idempotency-Key header required): a HOLD quantity at the QC area, or a REJECTED one
     * at the NG area, back to QC_RELEASED at the QC area; also goods back from the customer, pending QC after their repair. Nothing moves until a second person approves it.
     */
    public function requestRelease(Request $request): JsonResponse
    {
        $data = $request->validate([
            'stockLineId' => ['required', 'uuid'],
            'qty' => ['required', 'string', 'regex:'.ReceiptController::QTY],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'qcLocationId' => ['nullable', 'uuid'],
            'semiFinishedLocationId' => ['nullable', 'uuid'],
        ]);
        $key = $this->key($request);
        $db = $this->db();
        $line = $this->stockLine($db, $data['stockLineId'], 'quality.inspection.submit');
        $hash = hash('sha256', json_encode(['QC_RELEASE_REQUEST', $line->id, $data], JSON_THROW_ON_ERROR));
        $previous = $this->postings->requested($db, $key, 'QC_DISPOSITION', $hash);
        if ($previous !== null) {
            return response()->json(['data' => ['documentId' => $previous, 'replayed' => true, 'status' => 'SUBMITTED']]);
        }

        $repairedReturn = $line->location_type === 'QC_AREA' && $line->stock_status === 'PENDING_QC';
        $outOfPolicy = $repairedReturn || ($line->location_type === 'QC_AREA' && $line->stock_status === 'HOLD') || ($line->location_type === 'NG_AREA' && $line->stock_status === 'REJECTED');
        if (! $outOfPolicy) {
            throw ValidationException::withMessages(['stockLineId' => Message::of('qc.holdOrRejected')]);
        }
        $this->requireNotReporter($db, $line, true);
        $this->precision($data['qty'], $line, 'qty');
        if (bccomp(self::num((string) $line->qty), self::num($data['qty']), 6) < 0) {
            throw ValidationException::withMessages(['qty' => Message::of('qc.onlyThere', ['qty' => $this->plain((string) $line->qty), 'unit' => $line->uom])]);
        }
        $semiFinished = $line->item_type === 'SEMI_FINISHED';
        $to = $semiFinished
            ? $this->semiFinishedDestination($db, (string) $line->plant_id, $data['semiFinishedLocationId'] ?? null)
            : ($line->location_type === 'QC_AREA' ? (string) $line->location_id : $this->area($db, (string) $line->plant_id, 'QC_AREA', $data['qcLocationId'] ?? null, 'qcLocationId'));
        $origin = $this->origin($db, $line, self::num($data['qty']));
        if ($repairedReturn && $origin !== StockOrigins::RETURNED) {
            throw ValidationException::withMessages(['stockLineId' => Message::of('qc.waitsInspection')]);
        }
        $result = $this->postings->submit($db, new PostingCommand('QC_DISPOSITION', (string) $line->plant_id, $key, [
            new PostingLeg('QC_RELEASE', (string) $line->location_id, (string) $line->item_id, $line->lot_id, (string) $line->stock_status, '-'.$data['qty']),
            new PostingLeg('QC_RELEASE', $to, (string) $line->item_id, $line->lot_id, $semiFinished ? 'UNRESTRICTED' : 'QC_RELEASED', $data['qty']),
        ], note: trim($data['reason']), requestHash: $hash), 'OUT_OF_POLICY');
        $mark = StockOrigins::mark($db, $origin);
        if ($mark !== null && ! $result['replayed']) {
            $mark($result['documentId']);
        }

        return response()->json(['data' => $result + ['status' => 'SUBMITTED']], $result['replayed'] ? 200 : 201);
    }

    /** Approve a release out of policy (Idempotency-Key header required): posted now, by the second person. */
    public function approve(Request $request, string $release): JsonResponse
    {
        $key = $this->key($request);
        $db = $this->db();
        $id = $this->releaseRequest($db, $release);
        // SoD-01 for the approver too: who reported the lot's output does not release it
        $own = $this->requireNotReporter($db, $db->selectOne(
            "select request -> 'legs' -> 0 ->> 'lotId' as lot_id, request -> 'legs' -> 0 ->> 'itemId' as item_id, plant_id from inventory_documents where id = ?",
            [$id],
        ) ?? throw new DomainProblem(404, 'NOT_FOUND', 'Not found'), true);

        $result = $this->postings->approve($db, $id, $key);
        $this->noteOwn($db, $own, $result);

        return $this->posted($db, $result);
    }

    /** Reject a release out of policy with the reason; nothing moves. 204, also when it was already rejected. */
    public function reject(Request $request, string $release): Response
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $db = $this->db();
        $this->postings->reject($db, $this->releaseRequest($db, $release), trim($data['reason']));

        return response()->noContent();
    }

    private function db(): EoraPostgresConnection
    {
        $db = DB::connection();

        return $db instanceof EoraPostgresConnection ? $db : throw new LogicException('Postings require the EORA PostgreSQL connection.');
    }

    private function key(Request $request): string
    {
        $key = (string) $request->header('Idempotency-Key', '');
        if (preg_match('/^[A-Za-z0-9._:-]{8,200}$/', $key) !== 1) {
            throw new DomainProblem(400, 'IDEMPOTENCY_KEY_REQUIRED', 'Idempotency key required', 'Send an Idempotency-Key header (8–200 letters, digits, . _ : -).');
        }

        return $key;
    }

    /** The stock line with its place and unit, when the actor holds $permission in its plant (404 otherwise unknown). */
    private function stockLine(EoraPostgresConnection $db, string $id, string $permission): stdClass
    {
        $line = $db->selectOne(
            'select b.id, b.plant_id, b.location_id, b.item_id, b.lot_id, b.stock_status, trim_scale(b.qty)::text as qty, l.location_type, i.item_type, u.code as uom, u.decimals, p.company_id
               from stock_balances b join locations l on l.id = b.location_id join items i on i.id = b.item_id join uoms u on u.id = i.base_uom_id
               join plants p on p.id = b.plant_id where b.id = ?',
            [strtolower($id)],
        ) ?? throw ValidationException::withMessages(['stockLineId' => Message::of('stock.unknownLine')]);
        $this->authorizer->authorize($db, $permission, Scope::plant((string) $line->plant_id, (string) $line->company_id));

        return $line;
    }

    /**
     * SoD-01, BR-QC-03: who reported this lot's output — or the output of the lot it was split from — does not decide its
     * quality (the database refuses it too). Output
     * without a lot (item not lot-controlled) shares one balance per item: whoever reported any output of that item in the
     * plant without a lot does not decide it. Except the Supervisor in single-operator mode (D-167): true, and the
     * decision is recorded as self-approved (noteOwn). W-7: a release is also never by who posted a repair of the lot.
     */
    private function requireNotReporter(EoraPostgresConnection $db, stdClass $line, bool $release): bool
    {
        // a lot split off keeps its origin: climb LOT_SPLIT edges only (consumed inputs are not this lot's output)
        $reporter = $db->selectOne(
            "with recursive line (lot_id) as (
               select ?::uuid where ?::uuid is not null
               union
               select g.from_lot_id from line join genealogy_edges g on g.to_lot_id = line.lot_id
                 join inventory_documents gd on gd.id = g.document_id and gd.doc_type = 'LOT_SPLIT')
             select 1 as ok from inventory_movements m join inventory_documents d on d.id = m.document_id
              where m.movement_code in ('OUTPUT_GOOD', 'OUTPUT_NG_REWORK', 'OUTPUT_NG_REJECT') and m.qty_signed > 0
                and (m.lot_id in (select lot_id from line) or (?::uuid is null and m.lot_id is null and m.item_id = ? and d.plant_id = ?))
                and d.posted_by = (select c.actor from ctx_api.context() c) limit 1",
            [$line->lot_id, $line->lot_id, $line->lot_id, $line->item_id, $line->plant_id],
        );
        $repaired = $release && $db->selectOne('select 1 as ok from eora_repair_posters(?, ?, ?) who where who = (select c.actor from ctx_api.context() c) limit 1',
            [$line->plant_id, $line->item_id, $line->lot_id]) !== null;
        if ($reporter === null && ! $repaired) {
            return false;
        }
        if (! $this->selfApproval->allowed($db)) {
            throw DomainProblem::because(403, 'SOD_VIOLATION', Message::of($reporter !== null ? 'qc.ownOutput' : 'qc.ownRepair'));
        }

        return true;
    }

    /** S-3: a quality decision on output the Supervisor reported is recorded as self-approved (in the request transaction). */
    private function noteOwn(EoraPostgresConnection $db, bool $own, PostingResult $result): void
    {
        if ($own && ! $result->replayed) {
            $this->selfApproval->note($db, 'inventory_document', $result->documentId);
        }
    }

    private function semiFinishedDestination(EoraPostgresConnection $db, string $plant, ?string $id): string
    {
        if ($id === null) {
            throw ValidationException::withMessages(['semiFinishedLocationId' => Message::of('qc.whereReceived')]);
        }

        return $this->area($db, $plant, 'RM_WAREHOUSE', $id, 'semiFinishedLocationId');
    }

    private function area(EoraPostgresConnection $db, string $plant, string $type, ?string $id, string $field): string
    {
        $row = $id !== null
            ? $db->selectOne("select id from locations where id = ? and plant_id = ? and location_type = ? and status = 'ACTIVE' for share", [strtolower($id), $plant, $type])
            : $db->selectOne("select id from locations where plant_id = ? and location_type = ? and status = 'ACTIVE' order by code limit 1 for share", [$plant, $type]);

        return (string) ($row ?? throw ValidationException::withMessages([$field => Message::of('location.ofType', ['type' => $type])]))->id;
    }

    /** The release request, when the actor approves releases in its plant (404 for anything else). */
    private function releaseRequest(EoraPostgresConnection $db, string $id): string
    {
        $id = strtolower($id);
        $doc = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id) === 1
            ? $db->selectOne("select d.plant_id, p.company_id from inventory_documents d join plants p on p.id = d.plant_id where d.id = ? and d.doc_type = 'QC_DISPOSITION' and d.requested_by is not null", [$id])
            : null;
        if ($doc === null) {
            throw new DomainProblem(404, 'NOT_FOUND', 'Not found');
        }
        $this->authorizer->authorize($db, 'quality.disposition_release.approve', Scope::plant((string) $doc->plant_id, (string) $doc->company_id));

        return $id;
    }

    /** Answers with the disposition; in a plant that receives released goods at once, with the FG receipt it made (D-171). */
    private function posted(EoraPostgresConnection $db, PostingResult $result): JsonResponse
    {
        $receipt = $this->toFg->receive($db, $result);

        // the posting answer of doc 24 §5.3; a disposition keeps the lot it decides
        return response()->json(['data' => $result->toArray() + ['replayed' => $result->replayed, 'lotId' => null, 'lotNo' => null,
            'fgReceiptId' => $receipt['id'] ?? null, 'fgReceiptNo' => $receipt['docNo'] ?? null]], $result->replayed ? 200 : 201);
    }

    private function precision(string $qty, stdClass $unit, string $field): void
    {
        $dot = strpos($qty, '.');
        $decimals = $dot === false ? 0 : strlen(rtrim(substr($qty, $dot + 1), '0'));
        if ($decimals > (int) $unit->decimals) {
            throw ValidationException::withMessages([$field => (int) $unit->decimals === 0
                ? Message::of('unit.whole', ['unit' => $unit->uom])
                : Message::of('unit.decimals', ['unit' => $unit->uom, 'decimals' => $unit->decimals])]);
        }
    }

    private static function text(mixed $value): ?string
    {
        $text = is_string($value) ? trim($value) : null;

        return $text === null || $text === '' ? null : $text;
    }

    /** @return numeric-string */
    private static function num(string $value): string
    {
        return is_numeric($value) ? $value : throw new LogicException("Not a quantity: {$value}");
    }

    private function plain(string $qty): string
    {
        return str_contains($qty, '.') ? (rtrim(rtrim($qty, '0'), '.') ?: '0') : $qty;
    }
}
