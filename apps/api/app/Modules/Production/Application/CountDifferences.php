<?php

declare(strict_types=1);

namespace App\Modules\Production\Application;

use App\Platform\Database\EoraPostgresConnection;

/**
 * Pieces of a process that a physical count did not find (A22, D-173 (7), doc 58 P-16): recorded by itself with the result or
 * the return that found it. The cause may stay empty and be filled in later; an empty one never holds anything up.
 */
final class CountDifferences
{
    /** NG that was forgotten and found later, an earlier count that was wrong, trial or setup, looked into but not known. */
    public const array CAUSES = ['NG_NOT_RECORDED', 'PREVIOUS_COUNT', 'SETUP', 'UNKNOWN'];

    /** Inside the posting of the document, whose legs the database compares the number with. */
    public static function record(EoraPostgresConnection $db, string $plantId, string $documentId, string $workOrderId, Stage $stage, ?string $lotId, string $qty, ?string $cause, ?string $note): void
    {
        $db->insert(
            'insert into count_differences (tenant_id, plant_id, document_id, work_order_id, stage_id, item_id, lot_id, qty, cause, note, cause_by, cause_at)
             select c.tenant, ?, ?, ?, ?, ?, ?, ?, x.cause, x.note, case when x.cause is null then null else c.actor end, case when x.cause is null then null else now() end
               from ctx_api.context() c cross join (select ?::text as cause, ?::text as note) x',
            [$plantId, $documentId, $workOrderId, $stage->id, $stage->inputItemId, $lotId, $qty, $cause, $cause === null ? null : $note],
        );
    }

    /**
     * What a document found, for its answer; null when it counted everything.
     *
     * @return ?array{id: string, qty: string, cause: ?string}
     */
    public static function of(EoraPostgresConnection $db, string $documentId): ?array
    {
        $d = $db->selectOne('select id, trim_scale(qty)::text as qty, cause from count_differences where document_id = ?', [$documentId]);

        return $d === null ? null : ['id' => (string) $d->id, 'qty' => (string) $d->qty, 'cause' => $d->cause === null ? null : (string) $d->cause];
    }
}
