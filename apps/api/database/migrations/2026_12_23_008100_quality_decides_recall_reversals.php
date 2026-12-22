<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The reversal of an FG recall is decided by a quality approver (A17 PR-3, doc 54 W-11; owner 2026-12-23), as the
 * reversal of a QC disposition is (D-113): it makes goods judged damaged deliverable again.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION eora_guard_recall_reversal_decision() RETURNS trigger LANGUAGE plpgsql SET search_path = '' AS $fn$
            BEGIN
              IF EXISTS (SELECT 1 FROM public.inventory_documents o WHERE o.tenant_id = NEW.tenant_id AND o.id = NEW.reverses_document_id AND o.doc_type = 'FG_RECALL')
                 AND NOT public.eora_actor_may('quality.fg_recall.approve', NEW.plant_id) THEN
                RAISE EXCEPTION 'the reversal of an FG recall is decided by a quality approver of its plant' USING ERRCODE = '42501';
              END IF;
              RETURN NEW;
            END
            $fn$;
            REVOKE ALL ON FUNCTION eora_guard_recall_reversal_decision() FROM PUBLIC;
            CREATE TRIGGER guard_recall_reversal_decision BEFORE UPDATE ON inventory_documents
              FOR EACH ROW WHEN (NEW.doc_type = 'REVERSAL' AND OLD.status = 'SUBMITTED' AND NEW.status IN ('POSTED', 'REJECTED'))
              EXECUTE FUNCTION eora_guard_recall_reversal_decision();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS guard_recall_reversal_decision ON inventory_documents;
            DROP FUNCTION IF EXISTS eora_guard_recall_reversal_decision();
            SQL);
    }
};
