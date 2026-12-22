<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A14 (doc 56, D-161, D-170): English and Indonesian per user.
 *
 * - `users.locale` exists since migration 000400 but nobody could choose it. `locale_set_at` tells a choice from that
 *   default: empty means the user follows the default language of the tenant they work in, so no user row is rewritten.
 * - `tenants.default_locale` is set by the operator (`eora:tenant:language`); the provisioner role may change only the
 *   tenant of its signed context (policy `tenant_provision_status`).
 * - `inbox_notifications.message_key` and `params` carry a bell message in a form the web app translates; `title` and
 *   `body` stay as the English text, also for every older message.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE users ADD COLUMN locale_set_at timestamptz;
            GRANT SELECT (locale_set_at), UPDATE (locale_set_at) ON users TO eora_app;

            ALTER TABLE tenants ADD COLUMN default_locale text NOT NULL DEFAULT 'en' CHECK (default_locale IN ('en', 'id'));
            GRANT UPDATE (default_locale) ON tenants TO eora_provisioner;

            ALTER TABLE inbox_notifications
              ADD COLUMN message_key text CHECK (message_key ~ '^[a-z][a-zA-Z0-9_.]{1,79}$'),
              ADD COLUMN params jsonb CHECK (jsonb_typeof(params) = 'object' AND pg_column_size(params) <= 4096),
              ADD CONSTRAINT inbox_params_need_key CHECK (params IS NULL OR message_key IS NOT NULL);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE inbox_notifications DROP COLUMN params, DROP COLUMN message_key;
            REVOKE UPDATE (default_locale) ON tenants FROM eora_provisioner;
            ALTER TABLE tenants DROP COLUMN default_locale;
            ALTER TABLE users DROP COLUMN locale_set_at;
            SQL);
    }
};
