<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Application;

use App\Modules\Inventory\Contracts\PostingCommand;
use App\Modules\Inventory\Contracts\PostingLeg;
use App\Modules\Inventory\Contracts\PostingResult;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Messages\Message;
use stdClass;

/**
 * QC OK to FG in one act (D-171, doc 57 R-1): in a plant that switched it on, what a disposition releases of a finished part
 * is received into the FG warehouse in the same transaction. The ledger keeps two documents (D-014); the receipt names its
 * disposition as its source, and the database holds it to exactly what was released (migration 008500).
 */
final readonly class ReleaseToFg
{
    /** `source_type` of an FG receipt that a QC release made. */
    public const string SOURCE = 'qc_disposition';

    public function __construct(private InventoryPostingService $postings) {}

    /**
     * Receives what `$disposition` released, when its plant does so at once; null when it does not or nothing finished was
     * released. A replayed disposition answers with the receipt it made.
     *
     * @return array{id: string, docNo: string}|null
     */
    public function receive(EoraPostgresConnection $db, PostingResult $disposition): ?array
    {
        if ($disposition->replayed) {
            return self::receiptOf($db, $disposition->documentId);
        }
        $released = $db->select(
            "select m.location_id, m.item_id, m.lot_id, trim_scale(m.qty_signed)::text as qty, d.plant_id
               from inventory_documents d join plants p on p.id = d.plant_id and p.qc_ok_to_fg join inventory_movements m on m.document_id = d.id
               join items i on i.id = m.item_id and i.item_type = 'FINISHED'
              where d.id = ? and m.movement_code = 'QC_RELEASE' and m.stock_status = 'QC_RELEASED' and m.qty_signed > 0",
            [$disposition->documentId],
        );
        if ($released === []) {
            return null;
        }
        $plant = (string) $released[0]->plant_id;
        // the location the FG Receipt page proposes; held until commit so it is not deactivated in between
        $to = (string) ($db->selectOne("select id from locations where plant_id = ? and location_type = 'FG_WAREHOUSE' and status = 'ACTIVE' order by code limit 1 for share", [$plant])
            ?? throw DomainProblem::because(409, 'NO_FG_LOCATION', Message::of('qc.noFgLocation')))->id;
        $legs = [];
        foreach ($released as $r) {
            $legs[] = new PostingLeg('FG_RECEIPT', (string) $r->location_id, (string) $r->item_id, $r->lot_id, 'QC_RELEASED', '-'.$r->qty);
            $legs[] = new PostingLeg('FG_RECEIPT', $to, (string) $r->item_id, $r->lot_id, 'UNRESTRICTED', (string) $r->qty);
        }
        // the disposition ran the commit checks now; the receipt is checked as a whole again, after its legs are written
        $db->statement('set constraints all deferred');
        // the same day as the release, also when that was asked on an earlier day
        $receipt = $this->postings->post($db, new PostingCommand('FG_RECEIPT', $plant, 'qc-fg-'.$disposition->documentId, $legs,
            effectiveDate: $disposition->productionDate, sourceType: self::SOURCE, sourceId: $disposition->documentId));

        return ['id' => $receipt->documentId, 'docNo' => $receipt->docNo];
    }

    /** @return array{id: string, docNo: string}|null the FG receipt a disposition made */
    public static function receiptOf(EoraPostgresConnection $db, string $disposition): ?array
    {
        $r = $db->selectOne("select id, doc_no from inventory_documents where doc_type = 'FG_RECEIPT' and source_type = ? and source_id = ?", [self::SOURCE, $disposition]);

        return $r instanceof stdClass ? ['id' => (string) $r->id, 'docNo' => (string) $r->doc_no] : null;
    }
}
