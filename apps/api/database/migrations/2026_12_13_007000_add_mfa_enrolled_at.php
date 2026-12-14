<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Two-step sign-in (A4, D-057, D-158): `users.mfa_enrolled_at` says whether an account has an authenticator, for the
 * account itself and the administrators of its tenants. Like `credential_version` it is written only by the auth
 * definer; the secret and the recovery codes live in the `auth` schema (database/bootstrap/20_auth.sql). After rolling back and
 * forward again, run the database bootstrap once more: it fills the column from the authenticators that are still there.
 *
 * The auth definer may also name who acted in its security events (`requested_id`): who reset an authenticator.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE users ADD COLUMN mfa_enrolled_at timestamptz;
            GRANT SELECT (mfa_enrolled_at) ON users TO eora_app;
            GRANT SELECT (mfa_enrolled_at), UPDATE (mfa_enrolled_at) ON users TO eora_auth_definer;
            GRANT INSERT (requested_id) ON security_events TO eora_auth_definer;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('REVOKE INSERT (requested_id) ON security_events FROM eora_auth_definer; ALTER TABLE users DROP COLUMN mfa_enrolled_at;');
    }
};
