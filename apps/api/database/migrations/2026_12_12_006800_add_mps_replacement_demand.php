<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Replacement obligations as planning demand (A10 PR-3, doc 45 §3.2, D-152): an MPS calculation keeps what is still owed for
 * a customer return as a demand of its own kind, `REPLACEMENT`, naming the obligation — never a schedule line. It nets as
 * firm demand. MPS calculated before this change keep their rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE mps_demands ADD COLUMN replacement_obligation_id uuid;
            ALTER TABLE mps_demands ADD CONSTRAINT mps_demands_replacement_obligation_fk
              FOREIGN KEY (tenant_id, replacement_obligation_id) REFERENCES replacement_obligations (tenant_id, id);
            ALTER TABLE mps_demands DROP CONSTRAINT mps_demands_kind_check;
            ALTER TABLE mps_demands ADD CONSTRAINT mps_demands_kind_check CHECK (kind IN ('FIRM', 'FORECAST', 'REPLACEMENT'));
            ALTER TABLE mps_demands DROP CONSTRAINT mps_demands_check;
            ALTER TABLE mps_demands ADD CONSTRAINT mps_demands_check CHECK ((kind = 'FIRM') = (schedule_line_id IS NOT NULL)
              AND (kind = 'FORECAST') = (forecast_line_id IS NOT NULL) AND (kind = 'REPLACEMENT') = (replacement_obligation_id IS NOT NULL))
              NOT VALID; -- every new row is checked; rows kept by an earlier down() have lost their obligation
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE mps_demands DROP CONSTRAINT mps_demands_check;
            ALTER TABLE mps_demands DROP COLUMN replacement_obligation_id;
            ALTER TABLE mps_demands ADD CONSTRAINT mps_demands_check CHECK ((kind = 'FIRM') = (schedule_line_id IS NOT NULL)
              AND (kind = 'FORECAST') = (forecast_line_id IS NOT NULL)) NOT VALID; -- replacement demand written meanwhile keeps its rows
            ALTER TABLE mps_demands DROP CONSTRAINT mps_demands_kind_check;
            ALTER TABLE mps_demands ADD CONSTRAINT mps_demands_kind_check CHECK (kind IN ('FIRM', 'FORECAST')) NOT VALID;
            SQL);
    }
};
