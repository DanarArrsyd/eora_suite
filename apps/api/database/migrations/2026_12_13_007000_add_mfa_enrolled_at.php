<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Two-step sign-in (A4, D-057, D-158): `users.mfa_enrolled_at` says whether an account has an authenticator, for the
 * account itself and the administrators of its tenants. Like `credential_version` it is written only by the auth
 * definer; the secret and the recovery codes live in the `auth` schema (database/bootstrap/20_auth.sql).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE users ADD COLUMN mfa_enrolled_at timestamptz;
            GRANT SELECT (mfa_enrolled_at) ON users TO eora_app;
            GRANT SELECT (mfa_enrolled_at), UPDATE (mfa_enrolled_at) ON users TO eora_auth_definer;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE users DROP COLUMN mfa_enrolled_at;');
    }
};
