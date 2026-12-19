<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A16 PR-3 (doc 53, D-164 R-8): an SPK line of a paired work order is as far as the part with more good and NG pieces (one
 * stroke makes both, so they are never added up). The line and release guards read it here, as SpkProgress does.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION eora_spk_line_done(t uuid, k uuid) RETURNS numeric LANGUAGE sql STABLE SET search_path = '' AS $fn$
              SELECT coalesce(max(p.qty), 0) FROM (
                SELECT sum(m.qty_signed) AS qty
                  FROM public.spk_lines x
                  JOIN public.production_runs r ON r.tenant_id = x.tenant_id AND r.spk_line_id = x.id
                  JOIN public.work_orders w ON w.tenant_id = r.tenant_id AND w.id = r.work_order_id
                  LEFT JOIN public.routing_versions v ON v.tenant_id = w.tenant_id AND v.id = w.routing_version_id
                  JOIN public.inventory_documents d ON d.tenant_id = r.tenant_id AND d.source_id = r.id AND d.doc_type = 'PRODUCTION_POSTING' AND d.status = 'POSTED'
                  JOIN public.inventory_movements m ON m.tenant_id = d.tenant_id AND m.document_id = d.id
                 WHERE x.tenant_id = t AND x.line_key = k AND m.item_id IN (w.item_id, v.paired_item_id) AND m.qty_signed > 0
                   AND m.movement_code IN ('OUTPUT_GOOD', 'OUTPUT_NG_REWORK', 'OUTPUT_NG_REJECT')
                 GROUP BY m.item_id) p
            $fn$;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION eora_spk_line_done(t uuid, k uuid) RETURNS numeric LANGUAGE sql STABLE SET search_path = '' AS $fn$
              SELECT coalesce(sum(m.qty_signed), 0)
                FROM public.spk_lines x
                JOIN public.production_runs r ON r.tenant_id = x.tenant_id AND r.spk_line_id = x.id
                JOIN public.work_orders w ON w.tenant_id = r.tenant_id AND w.id = r.work_order_id
                JOIN public.inventory_documents d ON d.tenant_id = r.tenant_id AND d.source_id = r.id AND d.doc_type = 'PRODUCTION_POSTING' AND d.status = 'POSTED'
                JOIN public.inventory_movements m ON m.tenant_id = d.tenant_id AND m.document_id = d.id
               WHERE x.tenant_id = t AND x.line_key = k AND m.item_id = w.item_id AND m.qty_signed > 0
                 AND m.movement_code IN ('OUTPUT_GOOD', 'OUTPUT_NG_REWORK', 'OUTPUT_NG_REJECT')
            $fn$;
            SQL);
    }
};
