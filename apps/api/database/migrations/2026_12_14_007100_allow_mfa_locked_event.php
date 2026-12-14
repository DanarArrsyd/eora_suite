<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Two-step sign-in (A4, D-158): the auth definer may also publish `auth.mfa_locked`, so the account and the administrators
 * of its tenants are told when wrong codes lock it (`auth.tell_codes_locked`, database/bootstrap/20_auth.sql). Still two
 * fixed types from one fixed source, INSERT only (doc 25 §2.3, R-26).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared("ALTER POLICY definer_insert ON outbox_events WITH CHECK (source = 'auth_web' AND event_type IN ('auth.password_reset_consumed', 'auth.mfa_locked'));");
    }

    public function down(): void
    {
        DB::unprepared("ALTER POLICY definer_insert ON outbox_events WITH CHECK (source = 'auth_web' AND event_type = 'auth.password_reset_consumed');");
    }
};
