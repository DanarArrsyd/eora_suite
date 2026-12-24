<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Application;

use App\Modules\Inventory\Contracts\PostingCommand;
use App\Modules\Inventory\Contracts\PostingLeg;
use App\Modules\Inventory\Contracts\PostingResult;
use App\Platform\Access\SelfApproval;
use App\Platform\Approvals\Approvals;
use App\Platform\Audit\AuditRecorder;
use App\Platform\Calendar\BusinessCalendar;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Messages\Message;
use App\Platform\Outbox\OutboxPublisher;
use Closure;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;

/**
 * The only writer of the ledger (ADR-0014, BR-INV-01; doc 04 §Inventory ledger posting specification). In the
 * caller's tenant transaction:
 *
 *  1. idempotency — the same key replays the stored result, another request under it is refused (409);
 *  2. calendar — production date, shift and calendar date at the plant (ADR-0012, BR-PER-04);
 *  3. period — the month of the effective date must be OPEN (BR-PER-01); the current and previous month open on
 *     first use (M3-D8), any other month must already exist;
 *  4. balances — every physical balance key is created when missing and locked FOR UPDATE in one sorted order
 *     (BR-INV-05), then checked: never negative (BR-INV-04), and a decrease of UNRESTRICTED stock never below its
 *     active allocations (BR-INV-08);
 *  5. official number per tenant + plant + type + year (D-049), document, legs, genealogy, balances;
 *  6. audit and outbox in the same transaction; the database's commit checks run before returning, so a refused
 *     posting answers here, not at the end of the request.
 *
 * Authorization is the caller's: the service posts what it is asked to post. Deadlocks and serialization failures are
 * retried by the caller's transaction (TenantTransaction attempts), safe because the posting is idempotent.
 */
final class InventoryPostingService
{
    /** Requests decided by a second person (D-060): never posted directly. */
    private const array REQUESTED = ['STOCK_ADJUSTMENT', 'REVERSAL', 'WO_CLOSE_EXCEPTION', 'OPENING_BALANCE', 'RETURN_TO_SENDER', 'FG_RECALL'];

    /** Material-owner guards of the ledger (D-135) in the user's words (D-136); the database keeps its own wording. */
    private const array OWNER_REFUSALS = [
        'customer-owned material only serves its owner customer work order' => 'ownerRefusal.workOrder',
        'customer-owned goods only serve their owner customer delivery' => 'ownerRefusal.delivery',
        'customer-owned goods only allocate to their owner customer' => 'ownerRefusal.allocation',
        'one production posting and all its outputs have one material owner' => 'ownerRefusal.oneOwner',
        'customer-owned output requires traceable customer material consumption' => 'ownerRefusal.customerOutput',
        'company-owned material stays in its owning company' => 'ownerRefusal.company',
        'a lot keeps its material owner' => 'ownerRefusal.lotOwner',
    ];

    /**
     * Documents posted directly in M3 (doc 32 M3-D2) with the codes of their legs; the others come with their documents in
     * M4 (issue, custody, return, production, QC, FG receipt, pick, shipment, scrap, rework).
     */
    private const array DIRECT = [
        'RM_RECEIPT' => ['RCPT_SUPPLIER'],
        'INCOMING_RELEASE' => ['INCOMING_RELEASE'],
        'MAT_TRANSFER' => ['TRANSFER_LOC'],
        'LOT_SPLIT' => ['LOT_SPLIT_OUT', 'LOT_SPLIT_IN'],
        // M4 step 3 (D-110): material issue to a released work order
        'MAT_ISSUE' => ['ISSUE_TO_PROD'],
        // M4 step 4 (D-111): measured consumption and output of a run, in one document
        'PRODUCTION_POSTING' => ['CONSUME', 'OUTPUT_GOOD', 'OUTPUT_NG_REWORK', 'OUTPUT_NG_REJECT', 'OUTPUT_SCRAP'],
        // M4 step 5 (D-113): quality disposition of a lot waiting at the QC area
        'QC_DISPOSITION' => ['QC_RELEASE', 'QC_HOLD', 'QC_REWORK', 'QC_REJECT'],
        // M4 step 6 (D-114): QC-released finished goods received into the FG warehouse
        'FG_RECEIPT' => ['FG_RECEIPT'],
        // M4 step 7a (D-115): allocated FG picked to staging for a schedule line, or staged goods put back (unpick)
        'PICK' => ['PICK'],
        // M4 step 7b (D-115, D-116): staged goods shipped to the customer
        // A10 (doc 45 §3.3): or goods that replace what the customer sent back
        'SHIPMENT' => ['SHIP', 'SHIP_REPLACEMENT'],
        // A10 (D-152, doc 45 §3.1): goods of one shipment back from the customer, held at a QC area
        'CUSTOMER_RETURN' => ['RETURN_FROM_CUSTOMER'],
        // A15 (D-162, doc 49 U-4): material at a work center re-allocated from a running work order to an unplanned one
        'MAT_REALLOCATE' => ['RETURN_FROM_PROD', 'ISSUE_TO_PROD'],
        // A17 (D-165, doc 54 W-4): what was repaired of a rework order, good and rejected
        'REWORK_POSTING' => ['REWORK_OUT', 'REWORK_IN'],
    ];

    /** Asked by one role and received by another with what was measured (D-110): a return, asked by production. */
    private const array RECEIVED = [
        // D-173 (7): and pieces of a process its count did not find, off the line
        'MAT_RETURN' => ['RETURN_FROM_PROD', 'COUNT_DIFFERENCE'],
    ];

    /** Requests decided by a second person, with the codes of their legs; reversals follow in M3 step 7. */
    private const array REQUEST_CODES = [
        'STOCK_ADJUSTMENT' => ['ADJ_PLUS', 'ADJ_MINUS'],
        // D-113: a release out of policy (from HOLD, or REJECTED back to released), asked by the inspector, decided by QCS
        'QC_DISPOSITION' => ['QC_RELEASE'],
        // D-117: a work order's material left at production, scrapped so the work order can close (PPC asks, CSA/INV decides)
        'WO_CLOSE_EXCEPTION' => ['WO_CLOSE_SCRAP'],
        // D-143: stock on the floor at go-live, asked by inventory control, decided by the controller
        'OPENING_BALANCE' => ['OPENING_IN'],
        // A10 (D-152 R-6): defective raw material back to its supplier or owner customer (MAT asks, INV decides)
        'RETURN_TO_SENDER' => ['RETURN_TO_SENDER'],
        // A17 PR-2 (D-165, doc 54 W-11): FG found damaged, back to the repair area (inspector asks, QCS decides)
        'FG_RECALL' => ['FG_RECALL'],
    ];

    private const array PREFIX = [
        'RM_RECEIPT' => 'RCV', 'INCOMING_RELEASE' => 'REL', 'MAT_ISSUE' => 'ISS', 'CUSTODY_ACCEPT' => 'CUS', 'MAT_TRANSFER' => 'TRF',
        'MAT_RETURN' => 'RTN', 'LOT_SPLIT' => 'SPL', 'PRODUCTION_POSTING' => 'PRD', 'QC_DISPOSITION' => 'QCD', 'FG_RECEIPT' => 'FGR',
        'PICK' => 'PCK', 'SHIPMENT' => 'SHP', 'WO_CLOSE_EXCEPTION' => 'WCX', 'SCRAP_DISPOSITION' => 'SCR', 'REWORK_POSTING' => 'RWK', 'STOCK_ADJUSTMENT' => 'ADJ', 'REVERSAL' => 'REV', 'OPENING_BALANCE' => 'OB', 'CUSTOMER_RETURN' => 'CRT', 'RETURN_TO_SENDER' => 'RTS', 'MAT_REALLOCATE' => 'RAL', 'FG_RECALL' => 'FRC',
    ];

    public function __construct(
        private readonly BusinessCalendar $calendar,
        private readonly AuditRecorder $audit,
        private readonly OutboxPublisher $outbox,
    ) {}

    /**
     * @param  ?Closure(string): void  $linked  writes that name the new document (a pick's consumed allocations, D-115),
     *                                          run before the database checks the whole posting
     */
    public function post(EoraPostgresConnection $db, PostingCommand $command, ?Closure $linked = null): PostingResult
    {
        if ($db->transactionLevel() === 0) {
            throw new LogicException('Postings run inside the tenant transaction.');
        }
        if (! isset(self::PREFIX[$command->docType])) {
            throw new DomainProblem(422, 'UNKNOWN_DOCUMENT_TYPE', 'Unknown document type', "There is no inventory document type {$command->docType}.");
        }
        if (in_array($command->docType, self::REQUESTED, true)) {
            throw DomainProblem::because(409, 'APPROVAL_REQUIRED', Message::of('posting.approval'));
        }

        if (! isset(self::DIRECT[$command->docType])) {
            throw new DomainProblem(422, 'DOCUMENT_TYPE_NOT_AVAILABLE', 'Not available yet', "{$command->docType} is posted with its own document from M4.");
        }

        // a request already posted answers as it did, whatever master data changed since (checked before the rules)
        $replay = $this->replay($db, $command);
        if ($replay !== null) {
            return $replay;
        }
        $this->checkLegs($db, $command);

        // a split takes one parent lot per document, so the parent's quantity out equals its children's in (conservation)
        if ($command->docType === 'LOT_SPLIT') {
            $parents = array_unique(array_map(static fn (PostingLeg $l) => $l->lotId, array_filter($command->legs, static fn (PostingLeg $l) => $l->movementCode === 'LOT_SPLIT_OUT')));
            if (count($parents) !== 1) {
                throw DomainProblem::because(422, 'LOT_SPLIT_ONE_PARENT', Message::of('split.oneParent'));
            }
        }

        $db->statement("set local lock_timeout = '3s'");
        $db->statement("set local statement_timeout = '10s'");

        try {
            $result = $this->write($db, $command);
            if ($linked !== null && ! $result->replayed) {
                $linked($result->documentId);
            }
            // the database checks the whole posting at commit (conservation, balance = ledger, codes, lots, genealogy);
            // run them now so a refusal is this posting's answer
            $db->statement('set constraints all immediate');
        } catch (QueryException $e) {
            throw $this->refusal($e) ?? $e;
        }

        return $result;
    }

    /**
     * What each leg means (doc 04 rows 1, 4, 7 and the incoming release, D-062): its code belongs to the document, its
     * sign and place fit the code, and only the incoming release changes status (BLOCKED → UNRESTRICTED in place).
     */
    private function checkLegs(EoraPostgresConnection $db, PostingCommand $command): void
    {
        // a reversal is built here from the document it reverses; the database checks it negates every leg exactly once
        if ($command->docType === 'REVERSAL') {
            foreach ($command->legs as $leg) {
                $leg->reversesMovementId !== null || throw new DomainProblem(422, 'INVALID_LEGS', 'Invalid legs', 'A reversal leg names the leg it reverses.');
            }

            return;
        }
        $types = [];
        $ids = array_values(array_unique(array_map(static fn (PostingLeg $l) => $l->locationId, $command->legs)));
        foreach ($db->select('select id, location_type from locations where id = any(?::uuid[])', ['{'.implode(',', $ids).'}']) as $row) {
            $types[(string) $row->id] = (string) $row->location_type;
        }
        $release = [];
        $itemTypes = [];
        $itemIds = array_values(array_unique(array_map(static fn (PostingLeg $l) => $l->itemId, $command->legs)));
        foreach ($db->select('select id, item_type, incoming_release_required from items where id = any(?::uuid[])', ['{'.implode(',', $itemIds).'}']) as $row) {
            $release[(string) $row->id] = (bool) $row->incoming_release_required;
            $itemTypes[(string) $row->id] = (string) $row->item_type;
        }
        $refuse = static fn (string $why) => throw new DomainProblem(422, 'INVALID_LEGS', 'Invalid legs', $why);
        // per stock line (item and lot; a split's parent and children are one line): one status, or one place for a release
        $lines = [];
        $places = [];
        $released = [];
        foreach ($command->legs as $leg) {
            $type = $types[$leg->locationId] ?? throw new DomainProblem(422, 'UNKNOWN_LOCATION', 'Unknown location', 'A leg names a location that does not exist.');
            $out = str_starts_with($leg->qty, '-');
            if (! in_array($leg->movementCode, (self::DIRECT + self::REQUEST_CODES + self::RECEIVED)[$command->docType], true)) {
                $refuse("A {$command->docType} does not post {$leg->movementCode}.");
            }
            if ($leg->reversesMovementId !== null) {
                $refuse('Only a reversal reverses a leg.');
            }
            if (($leg->scheduleLineId !== null || $leg->replacementObligationId !== null) && ! in_array($command->docType, ['PICK', 'SHIPMENT'], true)) {
                $refuse("A {$command->docType} does not name a schedule line.");
            }
            if ($leg->woId !== null && ! in_array($command->docType, ['MAT_ISSUE', 'MAT_RETURN', 'MAT_REALLOCATE', 'LOT_SPLIT', 'STOCK_ADJUSTMENT', 'PRODUCTION_POSTING', 'WO_CLOSE_EXCEPTION', 'REWORK_POSTING'], true)) {
                $refuse("A {$command->docType} does not name a work order.");
            }
            match ($command->docType) {
                // BR-ISS-06, D-062: an item that needs its incoming release is received BLOCKED, any other UNRESTRICTED
                'RM_RECEIPT' => (($out ? $type === 'V_SUPPLIER' : $type === 'RM_WAREHOUSE')
                        && $leg->stockStatus === (($release[$leg->itemId] ?? false) ? 'BLOCKED' : 'UNRESTRICTED'))
                    || $refuse('A receipt moves from the supplier into a raw-material location, BLOCKED when the item needs its incoming release, UNRESTRICTED otherwise.'),
                'INCOMING_RELEASE' => ($leg->stockStatus === ($out ? 'BLOCKED' : 'UNRESTRICTED') && $type === 'RM_WAREHOUSE')
                    || $refuse('An incoming release turns BLOCKED raw material into UNRESTRICTED stock in place, in a raw-material location.'),
                // doc 04 row 12: ADJ_PLUS comes from the adjustment location into stock, ADJ_MINUS goes back to it
                'STOCK_ADJUSTMENT' => (($leg->movementCode === 'ADJ_PLUS') === $out ? $type === 'V_ADJUSTMENT' : ! str_starts_with($type, 'V_'))
                    || $refuse('An adjustment moves stock between the plant\'s adjustment location and one physical location.'),
                // D-143: out of the plant's opening location into a raw-material or FG warehouse location
                'OPENING_BALANCE' => ($leg->woId === null && ($out ? $type === 'V_OPENING' : in_array($type, ['RM_WAREHOUSE', 'FG_WAREHOUSE'], true)))
                    || $refuse('An opening balance moves stock from the opening location into a raw-material or FG warehouse location.'),
                // doc 04 rows 3 and 6: an issue moves UNRESTRICTED raw material to Material at Production, a return back
                'MAT_ISSUE', 'MAT_RETURN' => ($leg->stockStatus === 'UNRESTRICTED' && $leg->woId !== null
                        && $type === ($leg->movementCode === 'COUNT_DIFFERENCE' && ! $out ? 'V_ADJUSTMENT' : ((($command->docType === 'MAT_ISSUE') === $out) ? 'RM_WAREHOUSE' : 'MAT_AT_PROD')))
                    || $refuse('An issue moves UNRESTRICTED material of its work order from a raw-material location to Material at Production; a return moves it back.'),
                // D-162, doc 49 U-4: UNRESTRICTED material stays at Material at Production and changes work order
                'MAT_REALLOCATE' => ($leg->stockStatus === 'UNRESTRICTED' && $leg->woId !== null && $type === 'MAT_AT_PROD'
                        && $leg->movementCode === ($out ? 'RETURN_FROM_PROD' : 'ISSUE_TO_PROD'))
                    || $refuse('A re-allocation moves UNRESTRICTED material at Material at Production from one work order to another.'),
                // doc 04 rows 5 and 8: consumption leaves Material at Production for V_CONSUMED, output comes from V_PRODUCED
                // A released semi-finished lot is received at a materials location. Other outcomes keep their QC/NG route.
                'QC_DISPOSITION' => ($leg->woId === null && (! $out && $leg->movementCode === 'QC_RELEASE' && ($itemTypes[$leg->itemId] ?? null) === 'SEMI_FINISHED'
                        ? $type === 'RM_WAREHOUSE' && $leg->stockStatus === 'UNRESTRICTED'
                        : in_array($type, ['QC_AREA', 'NG_AREA'], true)))
                    || $refuse('A disposition moves a lot between QC, NG and the materials warehouse for released semi-finished stock.'),
                // D-165 (doc 54 W-4): REWORK out of the NG area; Good back to a QC area as PENDING_QC, Reject to an NG area
                // D-173 (4): repaired pieces of a process back to its line, or to a rack once their work order is closed
                'REWORK_POSTING' => (($leg->woId !== null) === ($type === 'MAT_AT_PROD') && $leg->movementCode === ($out ? 'REWORK_OUT' : 'REWORK_IN')
                        && in_array("{$type} {$leg->stockStatus}", $out ? ['NG_AREA REWORK'] : ['QC_AREA PENDING_QC', 'NG_AREA REJECTED', 'MAT_AT_PROD UNRESTRICTED', 'RM_WAREHOUSE UNRESTRICTED'], true))
                    || $refuse('A rework posting moves REWORK stock of the NG area to the QC area for inspection or to rejected stock.'),
                // doc 04 row 10, BR-FG-01: QC_RELEASED out of the QC area, into the FG warehouse as UNRESTRICTED
                'FG_RECEIPT' => ($leg->woId === null && ($out ? $type === 'QC_AREA' && $leg->stockStatus === 'QC_RELEASED' : $type === 'FG_WAREHOUSE' && $leg->stockStatus === 'UNRESTRICTED'))
                    || $refuse('An FG receipt moves QC-released stock from the QC area into the FG warehouse as unrestricted stock.'),
                // doc 04 row 11, D-115: UNRESTRICTED goods of a schedule line between an FG rack and staging
                'PICK' => ($leg->woId === null && ($leg->scheduleLineId === null) !== ($leg->replacementObligationId === null) && $leg->stockStatus === 'UNRESTRICTED' && in_array($type, ['FG_WAREHOUSE', 'STAGING'], true))
                    || $refuse('A pick moves unrestricted goods of a schedule line or a replacement between an FG warehouse location and staging.'),
                // BR-PLN-03, D-117: a work order's UNRESTRICTED material from Material at Production to a scrap yard
                'WO_CLOSE_EXCEPTION' => ($leg->stockStatus === 'UNRESTRICTED' && ($out ? $type === 'MAT_AT_PROD' && $leg->woId !== null : $type === 'SCRAP_YARD' && $leg->woId === null))
                    || $refuse('A close exception moves a work order\'s material from Material at Production to a scrap yard.'),
                // doc 04 row 11, BR-FG-03: UNRESTRICTED goods of a schedule line from staging to the customer
                'SHIPMENT' => ($leg->woId === null && ($leg->movementCode === 'SHIP' ? $leg->scheduleLineId !== null && $leg->replacementObligationId === null
                        : $leg->scheduleLineId === null && $leg->replacementObligationId !== null) && $leg->stockStatus === 'UNRESTRICTED' && $type === ($out ? 'STAGING' : 'V_CUSTOMER'))
                    || $refuse('A shipment moves unrestricted goods of a schedule line or a replacement from staging to the customer.'),
                // doc 45 §3.1, R-2/R-3: back from the customer into a QC area on hold; the schedule line keeps what it delivered
                'CUSTOMER_RETURN' => ($leg->woId === null && ($out ? $type === 'V_CUSTOMER' && $leg->stockStatus === 'UNRESTRICTED' : $type === 'QC_AREA' && $leg->stockStatus === 'HOLD'))
                    || $refuse('A customer return moves goods from the customer into a QC area on hold.'),
                // doc 45 §3.5: raw material out of the warehouse to whoever sent it, in the status it has
                'RETURN_TO_SENDER' => ($leg->woId === null && in_array($leg->stockStatus, ['UNRESTRICTED', 'BLOCKED'], true) && $type === ($out ? 'RM_WAREHOUSE' : 'V_SUPPLIER'))
                    || $refuse('A return to sender moves raw material from a raw-material location back to its supplier or owner.'),
                // D-165 (doc 54 W-11): unrestricted finished goods out of the FG warehouse to the repair area
                'FG_RECALL' => ($leg->woId === null && ($itemTypes[$leg->itemId] ?? null) === 'FINISHED'
                        && "{$type} {$leg->stockStatus}" === ($out ? 'FG_WAREHOUSE UNRESTRICTED' : 'NG_AREA REWORK'))
                    || $refuse('A recall moves unrestricted finished goods from the FG warehouse to the repair area.'),
                'PRODUCTION_POSTING' => ($leg->movementCode === 'CONSUME'
                        ? ($out ? $type === 'MAT_AT_PROD' && $leg->woId !== null && $leg->measurementMethod !== null : $type === 'V_CONSUMED' && $leg->woId === null)
                        : ($out ? $type === 'V_PRODUCED' : ! str_starts_with($type, 'V_'))
                            // D-173: a process hands its pieces to the next one's line, for the same work order
                            && ($leg->woId === null || (! $out && $leg->movementCode === 'OUTPUT_GOOD' && $type === 'MAT_AT_PROD')))
                    || $refuse('A production posting consumes from its work order\'s Material at Production and puts its output into physical locations.'),
                default => ! str_starts_with($type, 'V_') || $refuse('A transfer or split moves between physical locations.'),
            };
            if ($command->docType === 'LOT_SPLIT' && $leg->lotId === null) {
                $refuse('A split moves lots of a lot-controlled item: every leg names its lot.');
            }
            $line = $leg->itemId.'|'.($command->docType === 'LOT_SPLIT' ? '' : (string) $leg->lotId);
            if ($command->docType === 'MAT_TRANSFER') {
                $places[$line][$out ? 'from' : 'to'][$leg->locationId] = true;
            }
            if (in_array($command->docType, ['PRODUCTION_POSTING', 'QC_DISPOSITION', 'REWORK_POSTING', 'FG_RECEIPT', 'CUSTOMER_RETURN', 'FG_RECALL'], true)) {
                // consumption and output change place and status by design (ADR-0004); the database checks each category
                continue;
            }
            if ($command->docType === 'INCOMING_RELEASE') {
                // released in place, rack by rack: what leaves BLOCKED at a location enters UNRESTRICTED there
                $released[$line.'|'.$leg->locationId] = bcadd($released[$line.'|'.$leg->locationId] ?? '0', self::num($leg->qty), 6);
            } else {
                $lines[$line][$leg->stockStatus] = true;
            }
        }
        foreach ($released as $net) {
            if (bccomp($net, '0', 6) !== 0) {
                $refuse('An incoming release turns BLOCKED stock into UNRESTRICTED stock at the same location, rack by rack.');
            }
        }
        // a transfer moves each line somewhere else
        foreach ($places as $p) {
            if (array_intersect_key($p['from'] ?? [], $p['to'] ?? []) !== []) {
                $refuse('A transfer moves stock to another location.');
            }
        }
        // a receipt, transfer or split keeps the status of each line it moves
        foreach ($lines as $values) {
            if (count($values) !== 1) {
                $refuse('Stock keeps its status when it moves; a status changes only by its own document.');
            }
        }
        if ($command->genealogy !== [] && ! in_array($command->docType, ['LOT_SPLIT', 'PRODUCTION_POSTING'], true)) {
            $refuse('Only a lot split or a production posting records genealogy.');
        }
        // a split's links are exactly its parent → child pairs, with the child leg's quantity (one link per child)
        $children = [];
        foreach ($command->legs as $leg) {
            if ($leg->movementCode === 'LOT_SPLIT_IN') {
                isset($children[(string) $leg->lotId]) && $refuse('A split moves into each child lot with one leg.');
                $children[(string) $leg->lotId] = $leg->qty;
            }
        }
        $parents = array_values(array_unique(array_map(static fn (PostingLeg $l) => (string) $l->lotId,
            array_filter($command->legs, static fn (PostingLeg $l) => $l->movementCode === 'LOT_SPLIT_OUT'))));
        $linked = [];
        // a production posting links each consumed lot to its output lot; the database checks it (ADR-0004)
        foreach ($command->docType === 'LOT_SPLIT' ? $command->genealogy : [] as $g) {
            if (! in_array($g->fromLotId, $parents, true) || ! isset($children[$g->toLotId]) || isset($linked[$g->toLotId])
                || bccomp(self::num($g->qtyFrom), self::num($children[$g->toLotId]), 6) !== 0 || bccomp(self::num($g->qtyTo), self::num($children[$g->toLotId]), 6) !== 0) {
                $refuse('A split links its parent to each of its children once, with the child\'s quantity.');
            }
            $linked[$g->toLotId] = true;
        }
    }

    /**
     * Submits a request decided by a second person (D-060): an adjustment (doc 04 row 12) with its reason code, for the
     * production day it is asked on. Nothing moves until it is approved. A retry under the same key answers with the
     * same request; the key used for another request is refused (409).
     *
     * @param  array<string, mixed>  $details  kept with the request beside its legs (an opening balance's lines, D-143)
     * @return array{documentId: string, replayed: bool}
     */
    public function submit(EoraPostgresConnection $db, PostingCommand $command, ?string $reasonCode, array $details = []): array
    {
        if (! isset(self::REQUEST_CODES[$command->docType])) {
            throw new DomainProblem(422, 'DOCUMENT_TYPE_NOT_AVAILABLE', 'Not available yet', "{$command->docType} is not requested this way.");
        }
        $previous = $this->requested($db, $command->idempotencyKey, $command->docType, $command->hash());
        if ($previous !== null) {
            return ['documentId' => $previous, 'replayed' => true];
        }
        $this->checkLegs($db, $command);
        $this->items($db, $command->legs);
        $this->physicalLocations($db, $command->plantId, $command->legs);
        $today = $this->calendar->resolve($db, $command->plantId, new DateTimeImmutable((string) $db->selectOne('select now()::text as t')->t))->productionDate;
        // an opening balance names its cut-over day (D-143, checked again when posted); anything else is asked for today
        $day = $command->effectiveDate ?? $today;
        if ($day > $today) {
            throw ValidationException::withMessages(['effectiveDate' => Message::of('posting.day', ['today' => $today])]);
        }
        $request = ['hash' => $command->hash(), 'legs' => array_map(static fn (PostingLeg $l) => [
            'movementCode' => $l->movementCode, 'locationId' => $l->locationId, 'itemId' => $l->itemId, 'lotId' => $l->lotId,
            'stockStatus' => $l->stockStatus, 'qty' => $l->qty, 'woId' => $l->woId,
        ], $command->legs)] + $details;
        $id = (string) $db->selectOne(
            "insert into inventory_documents (tenant_id, plant_id, doc_type, status, effective_date, requested_by, submitted_at, reason_code, note, request, idempotency_key, source_type, source_id)
             values ((select c.tenant from ctx_api.context() c), ?, ?, 'SUBMITTED', ?, (select c.actor from ctx_api.context() c), now(), ?, ?, ?::jsonb, ?, ?, ?)
             returning id",
            [$command->plantId, $command->docType, $day, $reasonCode, $command->note, json_encode($request, JSON_THROW_ON_ERROR), $command->idempotencyKey, $command->sourceType, $command->sourceId],
        )->id;
        $this->audit->record($db, 'inventory_document.submitted', 'inventory_document', $id, null,
            (array) $db->selectOne('select * from inventory_documents where id = ?', [$id]), ['docType' => $command->docType, 'reasonCode' => $reasonCode], $command->plantId);
        $this->outbox->publish($db, 'inventory.request_submitted', 'inventory_document', $id, ['docType' => $command->docType, 'plantId' => $command->plantId]);
        self::tellDeciders($db, $command->docType, $id);

        return ['documentId' => $id, 'replayed' => false];
    }

    /**
     * Requests the reversal of a posted document (doc 04 row 13, D-060, D-101): every leg negated with its own code, for
     * the production day it is asked on, with the reason. Nothing moves until a second person approves it. A reversal is
     * never reversed; a document is reversed once (a pending request blocks another).
     *
     * @return array{documentId: string, replayed: bool}
     */
    public function submitReversal(EoraPostgresConnection $db, string $documentId, string $key, string $reason, ?string $evidence = null): array
    {
        $hash = hash('sha256', json_encode(['REVERSAL', $documentId, $reason, $evidence], JSON_THROW_ON_ERROR));
        $previous = $this->requested($db, $key, 'REVERSAL', $hash);
        if ($previous !== null) {
            return ['documentId' => $previous, 'replayed' => true];
        }
        $original = $this->reversible($db, $documentId);
        // D-171 R-3: an FG receipt that a QC release made and that release are one act: asked for either, both are undone
        if ($original->doc_type === 'FG_RECEIPT' && $original->source_type === ReleaseToFg::SOURCE) {
            $original = $this->reversible($db, (string) $original->source_id);
        }
        $receipt = $original->doc_type === 'QC_DISPOSITION' ? ReleaseToFg::receiptOf($db, (string) $original->id) : null;
        if ($original->doc_type === 'REVERSAL' || $original->status !== 'POSTED') {
            throw DomainProblem::because(409, 'INVALID_STATE_TRANSITION', Message::of($original->doc_type === 'REVERSAL' ? 'reversal.ofReversal' : 'reversal.onlyPosted'));
        }
        if ($db->selectOne("select 1 as pending from inventory_documents where reverses_document_id = ? and status <> 'REJECTED'", [$original->id]) !== null) {
            throw DomainProblem::because(409, 'REVERSAL_PENDING', Message::of('reversal.pending', ['document' => $original->doc_no]));
        }
        self::requireReturnsReversible($db, $original);
        self::requireQualityStockThere($db, $original);
        if ($receipt !== null) {
            self::requireStillInFg($db, $receipt['id']);
        }
        $id = $this->insertReversal($db, $original, $key, $hash, $reason, $evidence, null);
        if ($receipt !== null) {
            $this->insertReversal($db, $this->reversible($db, $receipt['id']), 'rev-fg-'.$id, $hash, $reason, $evidence, $id);
            // the database checks that both halves are asked together
            $db->statement('set constraints all immediate');
            $db->statement('set constraints all deferred');
        }
        self::tellDeciders($db, 'REVERSAL', $id);

        return ['documentId' => $id, 'replayed' => false];
    }

    private function reversible(EoraPostgresConnection $db, string $documentId): stdClass
    {
        return $db->selectOne('select id, plant_id, doc_type, status, doc_no, effective_date::text as effective_date, source_type, source_id from inventory_documents where id = ? for share', [$documentId])
            ?? throw new DomainProblem(404, 'NOT_FOUND', 'Not found');
    }

    /** D-171 R-3: what the receipt put in the FG warehouse is still there and not allocated; approved, the ledger checks it again. */
    private static function requireStillInFg(EoraPostgresConnection $db, string $receipt): void
    {
        $gone = $db->selectOne(
            "select 1 as gone from inventory_movements m
               left join stock_balances b on b.plant_id = m.plant_id and b.location_id = m.location_id and b.item_id = m.item_id and b.lot_id is not distinct from m.lot_id
                and b.stock_status = m.stock_status and b.ownership = m.ownership and b.uom_id = m.uom_id
              where m.document_id = ? and m.stock_status = 'UNRESTRICTED' and m.qty_signed > 0
                and coalesce(b.qty, 0) - coalesce((select sum(a.qty) from stock_allocations a where a.balance_id = b.id and a.status = 'ACTIVE'), 0) < m.qty_signed limit 1",
            [$receipt],
        );
        if ($gone !== null) {
            throw DomainProblem::because(409, 'REVERSAL_BLOCKED_BY_DOWNSTREAM', Message::of('reversal.stockMoved'));
        }
    }

    /**
     * The request itself: every leg of $original negated, in the open period or as a closed-period correction.
     *
     * @param  ?string  $with  the reversal it is decided with (the receipt of a QC release); null for a request of its own
     */
    private function insertReversal(EoraPostgresConnection $db, stdClass $original, string $key, string $hash, string $reason, ?string $evidence, ?string $with): string
    {
        $documentId = (string) $original->id;
        $legs = array_map(static fn (stdClass $m) => [
            'movementCode' => $m->movement_code, 'locationId' => $m->location_id, 'itemId' => $m->item_id, 'lotId' => $m->lot_id,
            'stockStatus' => $m->stock_status, 'qty' => $m->qty, 'reversesMovementId' => $m->id, 'woId' => $m->wo_id, 'scheduleLineId' => $m->schedule_line_id,
            'replacementObligationId' => $m->replacement_obligation_id,
        ], $db->select(
            'select id, movement_code, location_id, item_id, lot_id, stock_status, trim_scale(-qty_signed)::text as qty, wo_id, schedule_line_id, replacement_obligation_id from inventory_movements where document_id = ? order by leg_no',
            [$documentId],
        ));
        $plant = (string) $original->plant_id;
        $day = $this->calendar->resolve($db, $plant, new DateTimeImmutable((string) $db->selectOne('select now()::text as t')->t))->productionDate;
        // BR-PER-02, D-102: a document of a closed month is corrected in the open period, as a correction with its evidence
        // FOR SHARE: a close of that month (which locks the period) waits for this request, then sees it as pending
        $closed = $db->selectOne("select status from inventory_periods where plant_id = ? and period = date_trunc('month', ?::date)::date for share",
            [$plant, $original->effective_date])?->status === 'CLOSED';
        if ($closed && ($evidence === null || trim($evidence) === '')) {
            throw ValidationException::withMessages(['evidence' => Message::of('reversal.evidence', ['document' => $original->doc_no])]);
        }
        $request = ['hash' => $hash, 'legs' => $legs] + ($closed ? ['evidence' => trim((string) $evidence)] : []);
        try {
            $id = (string) $db->selectOne(
                "insert into inventory_documents (tenant_id, plant_id, doc_type, status, effective_date, requested_by, submitted_at, note, request, reverses_document_id,
                                                  correction_of_document_id, original_effective_date, reason_code, idempotency_key, source_type, source_id)
                 values ((select c.tenant from ctx_api.context() c), ?, 'REVERSAL', 'SUBMITTED', ?, (select c.actor from ctx_api.context() c), now(), ?, ?::jsonb, ?, ?, ?::date, ?, ?, ?, ?)
                 returning id",
                [$plant, $day, $reason, json_encode($request, JSON_THROW_ON_ERROR), $documentId, $closed ? $documentId : null,
                    $closed ? $original->effective_date : null, $closed ? 'CLOSED_PERIOD' : null, $key, $with === null ? null : 'reversal', $with],
            )->id;
        } catch (QueryException $e) {
            // the database's one-reversal-per-document index: another request won the race
            throw $e->getCode() === '23505' && str_contains($e->getMessage(), 'reversal_uq')
                ? DomainProblem::because(409, 'REVERSAL_PENDING', Message::of('reversal.pending', ['document' => $original->doc_no]))
                : $e;
        }
        $this->audit->record($db, 'inventory_document.submitted', 'inventory_document', $id, null,
            (array) $db->selectOne('select * from inventory_documents where id = ?', [$id]), ['docType' => 'REVERSAL', 'reverses' => $original->doc_no], $plant);
        $this->outbox->publish($db, 'inventory.request_submitted', 'inventory_document', $id, ['docType' => 'REVERSAL', 'plantId' => $plant]);

        return $id;
    }

    /**
     * Holds $key until the caller's transaction ends, then answers with the request already submitted under it (its id),
     * null when the key is new; 409 when the key was used for another request. Callers claim the key this way before
     * checking stock or master data that may have changed since.
     */
    public function requested(EoraPostgresConnection $db, string $key, string $docType, string $hash): ?string
    {
        $this->lockKey($db, $key);
        $previous = $db->selectOne("select id, doc_type, request ->> 'hash' as hash from inventory_documents where idempotency_key = ?", [$key]);
        if ($previous === null) {
            // one key, one command: a key that posted (or approved) something never submits a request
            if ($db->selectOne('select 1 as used from idempotency_records where idempotency_key = ?', [$key]) !== null) {
                throw new DomainProblem(409, 'IDEMPOTENCY_KEY_REUSED', 'Idempotency key reused', 'This key was used for another request. Send a new key for a new request.');
            }

            return null;
        }
        if ($previous->doc_type !== $docType || $previous->hash !== $hash) {
            throw new DomainProblem(409, 'IDEMPOTENCY_KEY_REUSED', 'Idempotency key reused', 'This key was used for another request. Send a new key for a new request.');
        }

        return (string) $previous->id;
    }

    /**
     * Posts a submitted request as it was submitted (D-060): the approver is the poster and never its requester; the
     * stock, period and allocation checks run now, at approval. Retried under the same key, it answers as it posted.
     *
     * @param  ?Closure(array<string, mixed>, string): list<array<string, mixed>>  $prepare  the legs to post, from the stored
     *                                                                                       request and its effective date
     */
    public function approve(EoraPostgresConnection $db, string $requestId, string $key, ?Closure $prepare = null): PostingResult
    {
        $hash = hash('sha256', 'approve:'.$requestId);
        $previous = $this->claim($db, $key, $hash);
        if ($previous !== null) {
            return $previous;
        }
        self::requireOwnDecision($db, $requestId);
        // D-171 R-3: the FG receipt of a QC release is undone first, so its goods are released stock again when the release is
        $half = $this->reversedWith($db, $requestId);
        if ($half !== null) {
            $release = $db->selectOne('select o.id, o.doc_type, o.doc_no from inventory_documents r join inventory_documents o on o.id = r.reverses_document_id where r.id = ? for update of r', [$requestId]);
            self::requireQualityStockThere($db, $release);
            $this->decide($db, $half, 'rev-fg-approve-'.$half, hash('sha256', 'approve:'.$half), null);
        }
        $result = $this->decide($db, $requestId, $key, $hash, $prepare);
        try {
            $db->statement('set constraints all immediate');
        } catch (QueryException $e) {
            throw $this->refusal($e) ?? $e;
        }
        self::tellRequester($db, $this->docType($db, $requestId), $requestId, 'approved');

        return $result;
    }

    /** The reversal decided together with $requestId: that of the FG receipt its QC release made (D-171 R-3). */
    private function reversedWith(EoraPostgresConnection $db, string $requestId): ?string
    {
        $id = $db->selectOne("select id from inventory_documents where doc_type = 'REVERSAL' and source_type = 'reversal' and source_id = ? and status = 'SUBMITTED'", [$requestId])?->id;

        return $id === null ? null : (string) $id;
    }

    /** A reversal asked together with another one is decided there, never on its own (the database holds it too). */
    private static function requireOwnDecision(EoraPostgresConnection $db, string $requestId): void
    {
        if ($db->selectOne("select 1 as half from inventory_documents where id = ? and doc_type = 'REVERSAL' and source_type = 'reversal'", [$requestId]) !== null) {
            throw DomainProblem::because(409, 'INVALID_STATE_TRANSITION', Message::of('reversal.withRelease'));
        }
    }

    private function docType(EoraPostgresConnection $db, string $id): string
    {
        return (string) $db->selectOne('select doc_type from inventory_documents where id = ?', [$id])?->doc_type;
    }

    /** Posts one submitted request; the caller runs the commit checks. @see approve() */
    private function decide(EoraPostgresConnection $db, string $requestId, string $key, string $hash, ?Closure $prepare): PostingResult
    {
        $doc = $this->decidable($db, $requestId) ?? throw new LogicException('An approval decides a submitted request.');
        if (isset(self::RECEIVED[$doc->doc_type])) {
            throw new LogicException('A return is received with what was measured, not approved.');
        }
        $request = json_decode((string) $doc->request, true, flags: JSON_THROW_ON_ERROR);
        // a request may need records made only when it is posted (an opening balance's new lots, D-143)
        if ($prepare !== null) {
            $request['legs'] = $prepare($request, (string) $doc->effective_date);
        }
        $command = new PostingCommand((string) $doc->doc_type, (string) $doc->plant_id, $key, array_values(array_map(static fn (array $l) => new PostingLeg(
            $l['movementCode'], $l['locationId'], $l['itemId'], $l['lotId'], $l['stockStatus'], $l['qty'], reversesMovementId: $l['reversesMovementId'] ?? null,
            woId: $l['woId'] ?? null, scheduleLineId: $l['scheduleLineId'] ?? null, replacementObligationId: $l['replacementObligationId'] ?? null,
        ), $request['legs'])), effectiveDate: (string) $doc->effective_date, note: $doc->note, requestHash: $hash);
        $this->checkLegs($db, $command);
        $reversed = $doc->reverses_document_id;
        if ($reversed !== null) {
            // the reversed document is held until the reversal commits; it must still be posted (not reversed meanwhile)
            $original = $db->selectOne('select status, plant_id, doc_no, effective_date::text as effective_date from inventory_documents where id = ? for update', [$reversed]);
            if ($original?->status !== 'POSTED') {
                throw DomainProblem::because(409, 'INVALID_STATE_TRANSITION', Message::of('reversal.already'));
            }
            // BR-PER-02, D-102: the document's month closed after the request was made: it is corrected only with evidence
            $closed = $db->selectOne("select 1 as closed from inventory_periods where plant_id = ? and period = date_trunc('month', ?::date)::date and status = 'CLOSED' for share",
                [$original->plant_id, $original->effective_date]) !== null;
            if ($closed && $doc->correction_of_document_id === null) {
                throw DomainProblem::because(409, 'CORRECTION_REQUIRED', Message::of('reversal.monthClosed', ['document' => $original->doc_no]));
            }
            $moved = $db->selectOne('select id, doc_type, doc_no from inventory_documents where id = ?', [$reversed]);
            self::requireReturnsReversible($db, $moved);
            self::requireQualityStockThere($db, $moved);
        }
        $db->statement("set local statement_timeout = '10s'");
        try {
            $result = $this->write($db, $command, $requestId);
            if ($reversed !== null) {
                $db->update("update inventory_documents set status = 'REVERSED' where id = ?", [$reversed]);
                // a reversed customer return owes nothing any more (doc 45 §3.4a)
                $db->update("update replacement_obligations set status = 'VOIDED' where return_document_id = ? and status = 'OPEN'", [$reversed]);
                // a rework order whose result is reversed has goods to repair again (doc 54 W-3)
                $reopened = $db->selectOne("update rework_orders set status = 'OPEN' where status = 'COMPLETED'
                    and id = (select source_id from inventory_documents where id = ? and doc_type = 'REWORK_POSTING') returning *", [$reversed]);
                if ($reopened !== null) {
                    $this->audit->record($db, 'rework_order.reopened', 'rework_order', (string) $reopened->id, ['status' => 'COMPLETED'], (array) $reopened,
                        ['reversedDocumentId' => $reversed], (string) $reopened->plant_id);
                }
            }
        } catch (QueryException $e) {
            throw $this->refusal($e) ?? $e;
        } catch (DomainProblem $e) {
            // doc 04 row 13: the stock the document moved has moved on; what came after is reversed first
            if ($reversed !== null && in_array($e->errorCode, ['INSUFFICIENT_STOCK', 'INSUFFICIENT_AVAILABLE'], true)) {
                throw DomainProblem::because(409, 'REVERSAL_BLOCKED_BY_DOWNSTREAM', Message::of('reversal.stockMoved'));
            }
            throw $e;
        }

        return $result;
    }

    /**
     * Doc 45 §3.4a: a shipment with a posted customer return is reversed after the return; a return is reversed only while
     * nothing of its replacement obligation was shipped (the database holds both too).
     */
    private static function requireReturnsReversible(EoraPostgresConnection $db, stdClass $original): void
    {
        if ($original->doc_type === 'SHIPMENT') {
            $return = $db->selectOne(
                "select string_agg(d.doc_no, ', ' order by d.doc_no) as docs from customer_returns r join inventory_documents d on d.id = r.document_id
                  where r.shipment_document_id = ? and d.status = 'POSTED'",
                [$original->id],
            )?->docs;
            if ($return !== null) {
                throw DomainProblem::because(409, 'REVERSAL_BLOCKED_BY_DOWNSTREAM', Message::of('reversal.returnedFirst', ['document' => $original->doc_no, 'return' => $return]));
            }
        }
        if ($original->doc_type === 'CUSTOMER_RETURN'
            && $db->selectOne("select 1 as ok from replacement_obligations where return_document_id = ? and (status not in ('OPEN', 'CANCELLED') or eora_replacement_committed(tenant_id, id) > 0)",
                [$original->id]) !== null) {
            throw DomainProblem::because(409, 'REVERSAL_BLOCKED_BY_DOWNSTREAM', Message::of('reversal.replacementUnderWay', ['document' => $original->doc_no]));
        }
        // QC decided (or was asked to decide) returned goods of its lots at its QC area since: their decision comes first
        if ($original->doc_type === 'CUSTOMER_RETURN' && $db->selectOne(
            "select 1 as ok from inventory_movements c join inventory_documents r on r.id = c.document_id
              join customer_return_dispositions x on true join inventory_documents q on q.id = x.document_id and q.status in ('POSTED', 'SUBMITTED')
             where c.document_id = ? and c.qty_signed > 0 and q.created_at >= r.posted_at
               and (exists (select 1 from inventory_movements m where m.document_id = q.id and m.location_id = c.location_id and m.item_id = c.item_id and m.lot_id is not distinct from c.lot_id and m.stock_status = c.stock_status)
                    or (q.request -> 'legs' -> 0 ->> 'locationId' = c.location_id::text and q.request -> 'legs' -> 0 ->> 'itemId' = c.item_id::text
                        and q.request -> 'legs' -> 0 ->> 'lotId' is not distinct from c.lot_id::text and q.request -> 'legs' -> 0 ->> 'stockStatus' = c.stock_status))
             limit 1",
            [$original->id],
        ) !== null) {
            throw DomainProblem::because(409, 'REVERSAL_BLOCKED_BY_DOWNSTREAM', Message::of('reversal.qcDecided', ['document' => $original->doc_no]));
        }
    }

    /**
     * D-165 (doc 54 W-4): goods this document put in quality (pending QC, hold, rework, rejected) are still there of their
     * own origin — production, repaired or back from the customer. The line may hold other goods of the same lot; those do
     * not stand in for goods decided, repaired or moved since (the database holds it too).
     */
    private static function requireQualityStockThere(EoraPostgresConnection $db, stdClass $original): void
    {
        foreach ($db->select(
            "select distinct m.item_id, m.lot_id from inventory_movements m join locations l on l.id = m.location_id and l.location_type in ('QC_AREA', 'NG_AREA')
              where m.document_id = ? order by 1, 2", [$original->id]) as $line) {
            StockOrigins::lock($db, (string) $line->item_id, $line->lot_id);
        }
        if ((bool) $db->selectOne('select eora_quality_stock_moved_on(?) as gone', [$original->id])->gone) {
            throw DomainProblem::because(409, 'REVERSAL_BLOCKED_BY_DOWNSTREAM', Message::of('reversal.qualityMoved', ['document' => $original->doc_no]));
        }
        // goods pulled back from FG and repaired or moved since: other goods of the lot do not stand in for them (doc 54 W-11)
        $repaired = $original->doc_type === 'FG_RECALL' ? $db->selectOne('select eora_recall_moved_on_by(?) as docs', [$original->id])?->docs : null;
        if ($repaired !== null) {
            throw DomainProblem::because(409, 'REVERSAL_BLOCKED_BY_DOWNSTREAM', Message::of('reversal.repairedSince', ['document' => $original->doc_no, 'repaired' => $repaired]));
        }
        // goods it sent to rework and an open rework order asks for (doc 16: downstream first)
        foreach ($db->select(
            "select m.location_id, m.item_id, m.lot_id, sum(m.qty_signed)::text as qty,
                    exists (select 1 from customer_return_dispositions r where r.document_id = m.document_id) as returned
               from inventory_movements m
               join locations l on l.id = m.location_id and l.location_type = 'NG_AREA'
              where m.document_id = ? and m.stock_status = 'REWORK' group by m.document_id, 1, 2, 3 having sum(m.qty_signed) > 0", [$original->id]) as $line) {
            $orders = StockOrigins::reworkOrdersShort($db, (string) $line->location_id, (string) $line->item_id, $line->lot_id, StockOrigins::num($line->qty), (bool) $line->returned);
            if ($orders !== null) {
                throw DomainProblem::because(409, 'REVERSAL_BLOCKED_BY_DOWNSTREAM', Message::of('reversal.reworkOpen', ['document' => $original->doc_no, 'orders' => $orders]));
            }
        }
    }

    /** Rejects a submitted request with the reason (D-060); nothing moves. Rejecting it again changes nothing. */
    public function reject(EoraPostgresConnection $db, string $requestId, string $reason): void
    {
        self::requireOwnDecision($db, $requestId);
        $half = $this->reversedWith($db, $requestId);
        $docType = $this->refuse($db, $requestId, $reason);
        if ($docType === null) {
            return;
        }
        if ($half !== null) {
            $this->refuse($db, $half, $reason);
        }
        self::tellRequester($db, $docType, $requestId, 'rejected', $reason);
    }

    /** Rejects one submitted request; its document type, null when it was rejected before. */
    private function refuse(EoraPostgresConnection $db, string $requestId, string $reason): ?string
    {
        $doc = $this->decidable($db, $requestId, rejecting: true);
        if ($doc === null) {
            return null;
        }
        $db->update(
            "update inventory_documents set status = 'REJECTED', decided_by = (select c.actor from ctx_api.context() c), decided_at = now(), reject_reason = ? where id = ?",
            [$reason, $requestId],
        );
        $this->audit->record($db, 'inventory_document.rejected', 'inventory_document', $requestId, (array) $doc,
            (array) $db->selectOne('select * from inventory_documents where id = ?', [$requestId]), ['reason' => $reason], (string) $doc->plant_id);
        $this->outbox->publish($db, 'inventory.request_rejected', 'inventory_document', $requestId, ['docType' => $doc->doc_type, 'plantId' => $doc->plant_id]);

        return (string) $doc->doc_type;
    }

    /** D-129: a request that waits for a second person reaches everyone who may decide it. */
    private static function tellDeciders(EoraPostgresConnection $db, string $docType, string $id): void
    {
        if (isset(Approvals::DOCUMENT_KINDS[$docType])) {
            app(Approvals::class)->requested($db, Approvals::DOCUMENT_KINDS[$docType], $id);
        }
    }

    /** D-129: the requester hears the decision. */
    private static function tellRequester(EoraPostgresConnection $db, string $docType, string $id, string $outcome, ?string $reason = null): void
    {
        if (isset(Approvals::DOCUMENT_KINDS[$docType])) {
            app(Approvals::class)->decided($db, Approvals::DOCUMENT_KINDS[$docType], $id, $outcome, $reason);
        }
    }

    /**
     * The submitted request, locked until the decision commits: 404 when unknown, 403 SOD_VIOLATION for its requester,
     * 409 INVALID_STATE_TRANSITION once decided (null for a request already rejected when $rejecting).
     */
    private function decidable(EoraPostgresConnection $db, string $requestId, bool $rejecting = false): ?stdClass
    {
        $doc = $db->selectOne(
            'select id, doc_type, plant_id, status, requested_by, effective_date::text as effective_date, note, request::text as request, reverses_document_id,
                    correction_of_document_id, source_id
               from inventory_documents where id = ? and requested_by is not null for update',
            [$requestId],
        ) ?? throw new DomainProblem(404, 'NOT_FOUND', 'Not found');
        // D-167: the Supervisor in single-operator mode decides their own request (the database records it)
        if ((string) $doc->requested_by === (string) $db->selectOne('select c.actor from ctx_api.context() c')->actor && ! app(SelfApproval::class)->allowed($db)) {
            throw DomainProblem::because(403, 'SOD_VIOLATION', Message::of('approval.secondPerson'));
        }
        if ($rejecting && $doc->status === 'REJECTED') {
            return null;
        }
        if ($doc->status !== 'SUBMITTED') {
            throw DomainProblem::because(409, 'INVALID_STATE_TRANSITION', Message::of('approval.decided'));
        }

        return $doc;
    }

    /**
     * Asks for a return (D-110, doc 04 row 6): production names the work order, its work center's Material at Production
     * location, the item, lot and quantity. Nothing moves until materials receives it. A retry under the same key answers
     * with the same request; the key used for another request is refused (409).
     *
     * @return array{documentId: string, replayed: bool}
     */
    public function requestReturn(EoraPostgresConnection $db, string $plantId, string $key, string $woId, string $locationId, string $itemId, ?string $lotId, string $qty, ?string $note, bool $nothingLeft = false): array
    {
        $hash = self::returnHash($plantId, $woId, $locationId, $itemId, $lotId, $qty, $note, $nothingLeft);
        $previous = $this->requested($db, $key, 'MAT_RETURN', $hash);
        if ($previous !== null) {
            return ['documentId' => $previous, 'replayed' => true];
        }
        $day = $this->calendar->resolve($db, $plantId, new DateTimeImmutable((string) $db->selectOne('select now()::text as t')->t))->productionDate;
        $request = ['hash' => $hash, 'asked' => ['locationId' => $locationId, 'itemId' => $itemId, 'lotId' => $lotId, 'qty' => $qty]
            // what the count was made against: the receipt writes off nothing that came to the line after it
            + ($nothingLeft ? ['nothingLeft' => true, 'there' => $this->atProduction($db, $woId, $locationId, $itemId, $lotId)] : [])];
        $id = (string) $db->selectOne(
            "insert into inventory_documents (tenant_id, plant_id, doc_type, status, effective_date, requested_by, submitted_at, note, request, source_type, source_id, idempotency_key)
             values ((select c.tenant from ctx_api.context() c), ?, 'MAT_RETURN', 'SUBMITTED', ?, (select c.actor from ctx_api.context() c), now(), ?, ?::jsonb, 'work_order', ?, ?)
             returning id",
            [$plantId, $day, $note, json_encode($request, JSON_THROW_ON_ERROR), $woId, $key],
        )->id;
        $this->audit->record($db, 'inventory_document.submitted', 'inventory_document', $id, null,
            (array) $db->selectOne('select * from inventory_documents where id = ?', [$id]), ['docType' => 'MAT_RETURN'], $plantId);
        $this->outbox->publish($db, 'materials.return_requested', 'inventory_document', $id, ['docType' => 'MAT_RETURN', 'plantId' => $plantId, 'workOrderId' => $woId]);

        return ['documentId' => $id, 'replayed' => false];
    }

    /**
     * Receives a return as measured (D-110, BR-ISS-05): out of the asked Material at Production location, into the chosen
     * raw-material location, with the weighed or counted quantity (which may differ from the asked one; both are kept).
     * Received by someone other than who asked; retried under the same key, it answers as it posted.
     *
     * When production said nothing is left there (D-173 (7), pieces of a process only), what the count did not find leaves
     * the line in the same document; $found records it with that document.
     *
     * @param  ?Closure(string $document, string $wo, string $item, ?string $lot, numeric-string $missing): void  $found
     */
    public function receiveReturn(EoraPostgresConnection $db, string $requestId, string $key, string $toLocationId, string $qty, ?Closure $found = null): PostingResult
    {
        $hash = self::receiveHash($requestId, $toLocationId, $qty);
        $previous = $this->claim($db, $key, $hash);
        if ($previous !== null) {
            return $previous;
        }
        $doc = $this->decidable($db, $requestId) ?? throw new LogicException('A receipt decides a submitted return.');
        if ($doc->doc_type !== 'MAT_RETURN') {
            throw new DomainProblem(404, 'NOT_FOUND', 'Not found');
        }
        $asked = json_decode((string) $doc->request, true, flags: JSON_THROW_ON_ERROR)['asked'];
        $wo = (string) $doc->source_id;
        $legs = bccomp(self::num($qty), '0', 6) === 0 ? [] : [
            new PostingLeg('RETURN_FROM_PROD', $asked['locationId'], $asked['itemId'], $asked['lotId'], 'UNRESTRICTED', '-'.$qty, woId: $wo),
            new PostingLeg('RETURN_FROM_PROD', $toLocationId, $asked['itemId'], $asked['lotId'], 'UNRESTRICTED', $qty, woId: $wo),
        ];
        $missing = '0';
        if ($asked['nothingLeft'] ?? false) {
            $there = $this->atProduction($db, $wo, $asked['locationId'], $asked['itemId'], $asked['lotId']);
            if (bccomp($there, self::num((string) $asked['there']), 6) !== 0) {
                throw DomainProblem::because(409, 'COUNT_OUTDATED', Message::of('return.countOutdated'));
            }
            $missing = bcsub($there, self::num($qty), 6);
            if (bccomp($missing, '0', 6) > 0) {
                $off = str_contains($missing, '.') ? rtrim(rtrim($missing, '0'), '.') : $missing;
                $adjust = (string) $db->selectOne("select id from locations where plant_id = ? and location_type = 'V_ADJUSTMENT'", [$doc->plant_id])->id;
                $legs[] = new PostingLeg('COUNT_DIFFERENCE', $asked['locationId'], $asked['itemId'], $asked['lotId'], 'UNRESTRICTED', '-'.$off, woId: $wo);
                $legs[] = new PostingLeg('COUNT_DIFFERENCE', $adjust, $asked['itemId'], $asked['lotId'], 'UNRESTRICTED', $off, woId: $wo);
            }
        }
        $command = new PostingCommand('MAT_RETURN', (string) $doc->plant_id, $key, $legs, effectiveDate: (string) $doc->effective_date, note: $doc->note, requestHash: $hash);
        $this->checkLegs($db, $command);
        $db->statement("set local statement_timeout = '10s'");
        try {
            $result = $this->write($db, $command, $requestId);
            if ($found !== null && bccomp($missing, '0', 6) > 0) {
                $found($requestId, $wo, (string) $asked['itemId'], $asked['lotId'] === null ? null : (string) $asked['lotId'], $missing);
            }
            $db->statement('set constraints all immediate');
        } catch (QueryException $e) {
            throw $this->refusal($e) ?? $e;
        }

        return $result;
    }

    /**
     * What a work order has of a lot at a work center, held until the posting commits.
     *
     * @return numeric-string
     */
    private function atProduction(EoraPostgresConnection $db, string $wo, string $location, string $item, ?string $lot): string
    {
        $db->select("select id from stock_balances where location_id = ? and item_id = ? and lot_id is not distinct from ?::uuid and stock_status = 'UNRESTRICTED' for update", [$location, $item, $lot]);

        return self::num((string) $db->selectOne(
            "select coalesce(sum(qty_signed), 0)::text as q from inventory_movements
              where wo_id = ? and location_id = ? and item_id = ? and lot_id is not distinct from ?::uuid and stock_status = 'UNRESTRICTED'",
            [$wo, $location, $item, $lot],
        )->q);
    }

    /** The hash a return request is replayed by: callers claim the key with it before checking anything that may change. */
    public static function returnHash(string $plantId, string $woId, string $locationId, string $itemId, ?string $lotId, string $qty, ?string $note, bool $nothingLeft = false): string
    {
        return hash('sha256', json_encode(['MAT_RETURN', $plantId, $woId, $locationId, $itemId, $lotId, $qty, $note, ...($nothingLeft ? ['nothingLeft'] : [])], JSON_THROW_ON_ERROR));
    }

    /** The hash a return receipt is replayed by (see returnHash()). */
    public static function receiveHash(string $requestId, string $toLocationId, string $qty): string
    {
        return hash('sha256', json_encode(['receive', $requestId, $toLocationId, $qty], JSON_THROW_ON_ERROR));
    }

    /**
     * M4-D3, BR-ISS-02: a work order never takes from Material at Production more than it has there (per work center, item,
     * lot and status), while the balance rows are locked; a reversal of an issue whose material has been returned or used
     * meets this as INSUFFICIENT_STOCK (REVERSAL_BLOCKED_BY_DOWNSTREAM).
     *
     * @param  array<string, stdClass>  $items
     */
    private function requireWorkOrderStock(EoraPostgresConnection $db, PostingCommand $command, array $items): void
    {
        $out = [];
        foreach ($command->legs as $leg) {
            if ($leg->woId !== null) {
                $k = implode('|', [$leg->woId, $leg->locationId, $leg->itemId, $leg->lotId ?? '', $leg->stockStatus]);
                $out[$k] = bcadd($out[$k] ?? '0', self::num($leg->qty), 6);
            }
        }
        foreach ($out as $k => $delta) {
            if (bccomp($delta, '0', 6) >= 0) {
                continue;
            }
            [$wo, $location, $item, $lot, $status] = explode('|', $k);
            $there = $db->selectOne(
                'select coalesce(sum(m.qty_signed), 0)::text as q, (select location_type from locations where id = ?) as type
                   from inventory_movements m where m.wo_id = ? and m.location_id = ? and m.item_id = ? and m.lot_id is not distinct from ?::uuid and m.stock_status = ? and m.uom_id = ?',
                [$location, $wo, $location, $item, $lot === '' ? null : $lot, $status, $items[$item]->base_uom_id],
            );
            if ($there->type === 'MAT_AT_PROD' && bccomp(bcadd(self::num((string) $there->q), $delta, 6), '0', 6) < 0) {
                throw DomainProblem::because(409, 'INSUFFICIENT_STOCK', Message::of('stock.workOrderHas', ['there' => $this->plain(self::num((string) $there->q)), 'needed' => $this->plain(bcmul($delta, '-1', 6))]));
            }
        }
    }

    private function lockKey(EoraPostgresConnection $db, string $key): void
    {
        if ($db->transactionLevel() === 0) {
            throw new LogicException('Postings run inside the tenant transaction.');
        }
        $db->statement("set local lock_timeout = '3s'");
        try {
            $db->selectOne("select pg_advisory_xact_lock(hashtextextended((select c.tenant from ctx_api.context() c)::text || ':' || ?, 0))", [$key]);
        } catch (QueryException $e) {
            throw $e->getCode() === '55P03'
                ? DomainProblem::because(409, 'IDEMPOTENCY_IN_PROGRESS', Message::of('posting.inProgress'))
                : $e;
        }
    }

    /**
     * Runs a write that is not a ledger posting (an allocation, D-115) once per key (ADR-0014 §4): a retry under the key
     * answers with the stored response, a key used for another command or request is refused.
     *
     * @param  Closure(): array<string, mixed>  $write
     * @return array{response: array<string, mixed>, replayed: bool}
     */
    public function once(EoraPostgresConnection $db, string $key, string $command, string $hash, Closure $write): array
    {
        $this->lockKey($db, $key);
        $stored = $db->selectOne('select command, request_hash, response from idempotency_records where idempotency_key = ?', [$key]);
        if ($stored !== null) {
            if ($stored->command !== $command || $stored->request_hash !== $hash) {
                throw new DomainProblem(409, 'IDEMPOTENCY_KEY_REUSED', 'Idempotency key reused', 'This key was used for another request. Send a new key for a new request.');
            }
            /** @var array<string, mixed> $response */
            $response = json_decode((string) $stored->response, true, flags: JSON_THROW_ON_ERROR);

            return ['response' => $response, 'replayed' => true];
        }
        if ($db->selectOne('select 1 as used from inventory_documents where idempotency_key = ?', [$key]) !== null) {
            throw new DomainProblem(409, 'IDEMPOTENCY_KEY_REUSED', 'Idempotency key reused', 'This key was used for another request. Send a new key for a new request.');
        }
        $response = $write();
        $db->insert(
            'insert into idempotency_records (tenant_id, idempotency_key, command, request_hash, response) values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?::jsonb)',
            [$key, $command, $hash, json_encode($response, JSON_THROW_ON_ERROR)],
        );

        return ['response' => $response, 'replayed' => false];
    }

    private function replay(EoraPostgresConnection $db, PostingCommand $command): ?PostingResult
    {
        return $this->previous($db, $command->idempotencyKey, $command->hash());
    }

    /**
     * Holds $key until the caller's transaction ends, then answers as previous(): a second request under the same key
     * waits for the first and replays its result instead of writing anything itself. Commands that create records before
     * posting (a receipt's lot) claim the key first, before checking master data that may have changed since.
     */
    public function claim(EoraPostgresConnection $db, string $key, string $hash): ?PostingResult
    {
        $this->lockKey($db, $key);

        return $this->previous($db, $key, $hash);
    }

    /**
     * The result already posted under $key for the request hashed as $hash, null when the key is new; 409 when the key
     * was used for another request.
     */
    public function previous(EoraPostgresConnection $db, string $key, string $hash): ?PostingResult
    {
        $stored = $db->selectOne('select request_hash, response from idempotency_records where idempotency_key = ?', [$key]);
        if ($stored === null) {
            // one key, one command: a key that submitted a request (adjustment) never posts anything else
            if ($db->selectOne('select 1 as used from inventory_documents where idempotency_key = ? and requested_by is not null', [$key]) !== null) {
                throw new DomainProblem(409, 'IDEMPOTENCY_KEY_REUSED', 'Idempotency key reused', 'This key was used for another request. Send a new key for a new posting.');
            }

            return null;
        }
        if ($stored->request_hash !== $hash) {
            throw new DomainProblem(409, 'IDEMPOTENCY_KEY_REUSED', 'Idempotency key reused', 'This key was used for another request. Send a new key for a new posting.');
        }
        $r = json_decode((string) $stored->response, true, flags: JSON_THROW_ON_ERROR);

        return new PostingResult($r['documentId'], $r['docNo'], $r['productionDate'], replayed: true);
    }

    /** @param  ?string  $requestId  the submitted request this posting decides (D-060); null for a direct posting */
    private function write(EoraPostgresConnection $db, PostingCommand $command, ?string $requestId = null): PostingResult
    {
        $now = new DateTimeImmutable((string) $db->selectOne('select now()::text as t')->t);
        $time = $this->calendar->resolve($db, $command->plantId, $now);
        $effective = $command->effectiveDate ?? $time->productionDate;
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $effective);
        if ($day === false || $day->format('Y-m-d') !== $effective || $effective > $time->productionDate) {
            throw DomainProblem::because(422, 'INVALID_EFFECTIVE_DATE', Message::of('posting.effectiveDate'));
        }
        // a backdated posting keeps the day it belongs to; the shift is resolved only for today's postings
        $backdated = $effective !== $time->productionDate;
        $this->requireOpenPeriod($db, $command->plantId, $effective, $time->calendarDate);

        $items = $this->items($db, $command->legs);
        $owners = [];
        foreach ($db->select("select id, case when owner_customer_id is null then 'OWN' else 'CUSTOMER' end as ownership from lots where id = any(?::uuid[])", ['{'.implode(',', array_filter(array_map(static fn (PostingLeg $l) => $l->lotId, $command->legs))).'}']) as $lot) {
            $owners[(string) $lot->id] = (string) $lot->ownership;
        }
        $physical = $this->physicalLocations($db, $command->plantId, $command->legs);
        $deltas = [];
        foreach ($command->legs as $leg) {
            if (isset($physical[$leg->locationId])) {
                $key = $this->balanceKey($command->plantId, $leg, $items[$leg->itemId]->base_uom_id, $owners[$leg->lotId] ?? 'OWN');
                $deltas[$key] = bcadd($deltas[$key] ?? '0', self::num($leg->qty), 6);
            }
        }
        $balances = $this->lockBalances($db, $deltas);
        $this->requireWorkOrderStock($db, $command, $items);

        $plantCode = (string) $db->selectOne('select code from plants where id = ?', [$command->plantId])->code;
        $year = (int) substr($effective, 0, 4);
        $number = (int) $db->selectOne(
            'insert into document_counters (tenant_id, plant_id, doc_type, year, last_no) values ((select c.tenant from ctx_api.context() c), ?, ?, ?, 1)
             on conflict (tenant_id, plant_id, doc_type, year) do update set last_no = document_counters.last_no + 1 returning last_no',
            [$command->plantId, $command->docType, $year],
        )->last_no;
        $docNo = sprintf('%s-%s-%d-%04d', self::PREFIX[$command->docType], $plantCode, $year, $number);

        $documentId = $requestId !== null
            // the request becomes the posted document, decided by the signed actor (the database refuses its requester)
            ? (string) $db->selectOne(
                "update inventory_documents set status = 'POSTED', doc_no = ?, production_date = ?, calendar_date = ?, shift_id = ?, shift_date = ?,
                        posted_at = now(), posted_by = (select c.actor from ctx_api.context() c), decided_by = (select c.actor from ctx_api.context() c), decided_at = now()
                  where id = ? returning id",
                [$docNo, $effective, $time->calendarDate, $backdated ? null : $time->shiftId, $backdated ? null : $time->shiftDate, $requestId],
            )->id
            : (string) $db->selectOne(
                'insert into inventory_documents (tenant_id, plant_id, doc_type, doc_no, status, effective_date, production_date, calendar_date, shift_id, shift_date,
                                                  posted_at, posted_by, note, source_type, source_id, idempotency_key, corrects_document_id)
                 values ((select c.tenant from ctx_api.context() c), ?, ?, ?, \'POSTED\', ?, ?, ?, ?, ?, now(), (select c.actor from ctx_api.context() c), ?, ?, ?, ?, ?)
                 returning id',
                [$command->plantId, $command->docType, $docNo, $effective, $effective, $time->calendarDate, $backdated ? null : $time->shiftId,
                    $backdated ? null : $time->shiftDate, $command->note, $command->sourceType, $command->sourceId, $command->idempotencyKey, $command->correctsDocumentId],
            )->id;

        foreach ($command->legs as $i => $leg) {
            $db->insert(
                'insert into inventory_movements (tenant_id, document_id, leg_no, movement_code, reverses_movement_id, plant_id, location_id, item_id, lot_id,
                                                  stock_status, uom_id, qty_signed, entered_qty, entered_uom_id, uom_conversion_id, wo_id, run_id,
                                                  measurement_method, measured_qty, measurement_evidence, reason_code, reason_note, schedule_line_id, replacement_obligation_id, ownership)
                 values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$documentId, $i + 1, $leg->movementCode, $leg->reversesMovementId, $command->plantId, $leg->locationId, $leg->itemId, $leg->lotId,
                    $leg->stockStatus, $items[$leg->itemId]->base_uom_id, $leg->qty, $leg->enteredQty, $leg->enteredUomId, $leg->uomConversionId, $leg->woId,
                    $command->sourceType === 'production_run' ? $command->sourceId : null,
                    $leg->measurementMethod, $leg->measuredQty, $leg->measurementEvidence, $leg->reasonCode, $leg->reasonNote, $leg->scheduleLineId, $leg->replacementObligationId, $owners[$leg->lotId] ?? 'OWN'],
            );
        }
        foreach ($command->genealogy as $g) {
            $db->insert(
                'insert into genealogy_edges (tenant_id, from_lot_id, to_lot_id, document_id, qty_from, uom_from, qty_to, uom_to)
                 values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?, ?, ?)',
                [$g->fromLotId, $g->toLotId, $documentId, $g->qtyFrom, $g->uomFrom, $g->qtyTo, $g->uomTo],
            );
        }
        foreach ($balances as $key => $balance) {
            $db->update('update stock_balances set qty = ? where id = ?', [$balance['qty'], $balance['id']]);
        }

        $this->audit->record($db, 'inventory_document.posted', 'inventory_document', $documentId, null,
            (array) $db->selectOne('select * from inventory_documents where id = ?', [$documentId]),
            ['docType' => $command->docType, 'docNo' => $docNo, 'legs' => count($command->legs)], $command->plantId);
        $this->outbox->publish($db, 'inventory.document_posted', 'inventory_document', $documentId,
            ['docType' => $command->docType, 'plantId' => $command->plantId]);

        $result = new PostingResult($documentId, $docNo, $effective);
        $db->insert(
            'insert into idempotency_records (tenant_id, idempotency_key, command, request_hash, response) values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?::jsonb)',
            [$command->idempotencyKey, 'inventory.post', $command->hash(), json_encode($result->toArray(), JSON_THROW_ON_ERROR)],
        );

        return $result;
    }

    /** BR-PER-01, M3-D8: the period of the day must be OPEN; this and last month open on first use. */
    private function requireOpenPeriod(EoraPostgresConnection $db, string $plantId, string $effective, string $today): void
    {
        $month = substr($effective, 0, 7).'-01';
        $current = substr($today, 0, 7).'-01';
        $previous = (new DateTimeImmutable($current))->modify('-1 month')->format('Y-m-d');
        if (in_array($month, [$current, $previous], true)) {
            $db->insert(
                'insert into inventory_periods (tenant_id, plant_id, period) values ((select c.tenant from ctx_api.context() c), ?, ?::date) on conflict (tenant_id, plant_id, period) do nothing',
                [$plantId, $month],
            );
        }
        // FOR SHARE: a close of this period (an UPDATE) waits for the posting, or the posting sees the close
        $status = $db->selectOne('select status from inventory_periods where plant_id = ? and period = ?::date for share', [$plantId, $month])?->status;
        if ($status !== 'OPEN') {
            throw DomainProblem::because(409, 'PERIOD_CLOSED', Message::of('posting.periodClosed', ['day' => $effective]));
        }
    }

    /**
     * @param  list<PostingLeg>  $legs
     * @return array<string, stdClass> item id => lot_controlled, base_uom_id
     */
    private function items(EoraPostgresConnection $db, array $legs): array
    {
        $ids = array_values(array_unique(array_map(static fn (PostingLeg $l) => $l->itemId, $legs)));
        $rows = $db->select('select id, lot_controlled, base_uom_id from items where id = any(?::uuid[])', ['{'.implode(',', $ids).'}']);
        $items = [];
        foreach ($rows as $row) {
            $items[(string) $row->id] = $row;
        }
        foreach ($ids as $id) {
            if (! isset($items[$id])) {
                throw new DomainProblem(422, 'UNKNOWN_ITEM', 'Unknown item', 'A leg names an item that does not exist.');
            }
        }

        return $items;
    }

    /**
     * @param  list<PostingLeg>  $legs
     * @return array<string, true> the legs' physical locations of this plant
     */
    private function physicalLocations(EoraPostgresConnection $db, string $plantId, array $legs): array
    {
        $ids = array_values(array_unique(array_map(static fn (PostingLeg $l) => $l->locationId, $legs)));
        $rows = $db->select('select id, location_type, plant_id from locations where id = any(?::uuid[])', ['{'.implode(',', $ids).'}']);
        $physical = [];
        foreach ($rows as $row) {
            if ((string) $row->plant_id !== $plantId) {
                throw new DomainProblem(422, 'LOCATION_OUTSIDE_PLANT', 'Location outside the plant', 'Every leg of a posting is at a location of its plant.');
            }
            if (! str_starts_with((string) $row->location_type, 'V_')) {
                $physical[(string) $row->id] = true;
            }
        }
        if (count($rows) !== count($ids)) {
            throw new DomainProblem(422, 'UNKNOWN_LOCATION', 'Unknown location', 'A leg names a location that does not exist.');
        }

        return $physical;
    }

    private function balanceKey(string $plantId, PostingLeg $leg, string $uomId, string $ownership): string
    {
        return implode('|', [$plantId, $leg->locationId, $leg->itemId, $leg->lotId ?? '', $leg->stockStatus, $ownership, $uomId]);
    }

    /**
     * Creates the missing balance rows and locks every affected row in key order (BR-INV-05), then applies the deltas
     * and checks them.
     *
     * @param  array<string, string>  $deltas  balance key => signed quantity
     * @return array<string, array{id: string, qty: string}> the new quantity per balance
     */
    private function lockBalances(EoraPostgresConnection $db, array $deltas): array
    {
        ksort($deltas, SORT_STRING);
        $out = [];
        foreach ($deltas as $key => $delta) {
            [$plant, $location, $item, $lot, $status, $ownership, $uom] = explode('|', $key);
            $lot = $lot === '' ? null : $lot;
            $db->insert(
                'insert into stock_balances (tenant_id, plant_id, location_id, item_id, lot_id, stock_status, ownership, uom_id, qty)
                 values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?, ?, ?, 0) on conflict do nothing',
                [$plant, $location, $item, $lot, $status, $ownership, $uom],
            );
            $row = $db->selectOne(
                'select id, qty::text as qty from stock_balances
                  where plant_id = ? and location_id = ? and item_id = ? and lot_id is not distinct from ?::uuid and stock_status = ? and ownership = ? and uom_id = ?
                  for update',
                [$plant, $location, $item, $lot, $status, $ownership, $uom],
            );
            $onHand = self::num((string) $row->qty);
            $delta = self::num($delta);
            $qty = bcadd($onHand, $delta, 6);
            if (bccomp($qty, '0', 6) < 0) {
                throw DomainProblem::because(409, 'INSUFFICIENT_STOCK', Message::of('stock.insufficient', ['there' => $this->plain($onHand), 'needed' => $this->plain(bcmul($delta, '-1', 6))]));
            }
            if ($status === 'UNRESTRICTED' && bccomp($delta, '0', 6) < 0) {
                $allocated = self::num((string) $db->selectOne("select coalesce(sum(qty), 0)::text as q from stock_allocations where balance_id = ? and status = 'ACTIVE'", [$row->id])->q);
                if (bccomp($qty, $allocated, 6) < 0) {
                    throw DomainProblem::because(409, 'INSUFFICIENT_AVAILABLE', Message::of('stock.allocated'));
                }
            }
            $out[$key] = ['id' => (string) $row->id, 'qty' => $qty];
        }

        return $out;
    }

    /** A refusal of the database's ledger checks as the posting's answer; null for anything else. */
    private function refusal(QueryException $e): ?DomainProblem
    {
        $state = (string) $e->getCode();
        if ($state === '23505' && str_contains($e->getMessage(), 'correction_uq')) {
            return DomainProblem::because(409, 'PRODUCTION_ALREADY_POSTED', Message::of('posting.corrected'));
        }
        if ($state === '23505' && str_contains($e->getMessage(), 'regular_production_uq')) {
            return DomainProblem::because(409, 'PRODUCTION_ALREADY_POSTED', Message::of('posting.shiftPosted'));
        }
        if ($state === '23505' && str_contains($e->getMessage(), 'idempotency_key')) {
            return DomainProblem::because(409, 'IDEMPOTENCY_IN_PROGRESS', Message::of('posting.inProgress'));
        }
        if ($state === '55P03') {
            return DomainProblem::because(409, 'STOCK_BUSY', Message::of('stock.busy'));
        }
        if (in_array($state, ['23514', '42501', '23503'], true)) {
            $message = $e->getPrevious()?->getMessage() ?? $e->getMessage();
            preg_match('/ERROR:\s+(.+?)(\n|\(Connection|$)/', $message, $m);
            $reason = trim($m[1] ?? '');

            $known = self::OWNER_REFUSALS[$reason] ?? ($reason === '' ? 'posting.refused' : null);

            // a refusal without a sentence of its own is shown as the database words it, in English only
            return $known !== null ? DomainProblem::because(422, 'POSTING_REFUSED', Message::of($known)) : new DomainProblem(422, 'POSTING_REFUSED', 'Posting refused', $reason);
        }

        return null;
    }

    /** @return numeric-string */
    private static function num(string $value): string
    {
        return is_numeric($value) ? $value : throw new LogicException("Not a quantity: {$value}");
    }

    private function plain(string $qty): string
    {
        return rtrim(rtrim($qty, '0'), '.') ?: '0';
    }
}
