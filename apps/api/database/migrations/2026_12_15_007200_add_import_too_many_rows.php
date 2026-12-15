<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A5 (D-159): an import file holds at most `eora.import.max_rows` data rows; a larger one fails as TOO_MANY_ROWS before
 * anything is staged.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE import_jobs DROP CONSTRAINT import_jobs_failure_code_check;
            ALTER TABLE import_jobs ADD CONSTRAINT import_jobs_failure_code_check
              CHECK (failure_code IN ('WORKER_LOST', 'HEADER_MISMATCH', 'UNREADABLE_FILE', 'NOT_ALLOWED', 'COMMIT_REFUSED', 'TOO_MANY_ROWS'));
            SQL);
    }

    /** Jobs already failed with TOO_MANY_ROWS stay as history: the old rule applies to new rows only (NOT VALID). */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE import_jobs DROP CONSTRAINT import_jobs_failure_code_check;
            ALTER TABLE import_jobs ADD CONSTRAINT import_jobs_failure_code_check
              CHECK (failure_code IN ('WORKER_LOST', 'HEADER_MISMATCH', 'UNREADABLE_FILE', 'NOT_ALLOWED', 'COMMIT_REFUSED')) NOT VALID;
            SQL);
    }
};
