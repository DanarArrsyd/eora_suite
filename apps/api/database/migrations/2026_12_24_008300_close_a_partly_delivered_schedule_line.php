<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A21 PR-3 (D-171, doc 57 §4): a kanban lowered to exactly what was delivered. The line closes as SUPERSEDED with its
 * delivered quantity and no successor, because nothing is left to deliver. Every other revision still names a newer
 * revision of its order line (D-122), and a line without a delivery is cancelled instead.
 */
return new class extends Migration
{
    private const string BEFORE = 'IF NOT EXISTS (SELECT 1 FROM public.delivery_schedule_lines s WHERE';

    private const string AFTER = 'IF NOT (NEW.superseded_by IS NULL AND OLD.status = \'PARTIALLY_FULFILLED\')
                 AND NOT EXISTS (SELECT 1 FROM public.delivery_schedule_lines s WHERE';

    public function up(): void
    {
        $this->patch(self::BEFORE, self::AFTER);
    }

    public function down(): void
    {
        $this->patch(self::AFTER, self::BEFORE);
    }

    private function patch(string $find, string $replace): void
    {
        $definition = (string) DB::selectOne("select pg_get_functiondef('eora_guard_schedule_revision()'::regprocedure) as d")->d;
        if (substr_count($definition, $find) !== 1) {
            throw new RuntimeException('eora_guard_schedule_revision(): the text to patch is not there exactly once.');
        }
        // the definition comes from the database itself, changed only by the constant texts above
        DB::connection()->getPdo()->exec(str_replace($find, $replace, $definition));
    }
};
