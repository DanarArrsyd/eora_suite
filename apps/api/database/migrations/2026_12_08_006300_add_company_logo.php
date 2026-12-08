<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Company logo for documents (D-150, O-010): the PNG the server produced from the uploaded image (trimmed, resized,
 * metadata dropped), stored with the company in the tenant's database so it follows tenant isolation (RLS on
 * companies), the backups and a restore. Never in the repository: a logo is tenant data.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE companies ADD COLUMN logo_png bytea CHECK (octet_length(logo_png) BETWEEN 1 AND 524288);
            ALTER TABLE companies ADD COLUMN logo_updated_at timestamptz;
            ALTER TABLE companies ADD CONSTRAINT companies_logo_stamp CHECK ((logo_png IS NULL) = (logo_updated_at IS NULL));
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE companies DROP CONSTRAINT companies_logo_stamp; ALTER TABLE companies DROP COLUMN logo_updated_at; ALTER TABLE companies DROP COLUMN logo_png;');
    }
};
