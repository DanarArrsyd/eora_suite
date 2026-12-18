<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A20 (doc 55 T-3, D-168): the operator renames a tenant, e.g. the practice tenant to "LATIHAN – bukan data asli", with
 * `eora:tenant:rename` (audited). The provisioner role already reads the tenant of its signed context (it inherits
 * eora_app's `tenant_self_read`); it now changes only the name, and the existing `tenant_provision_status` policy keeps the
 * update to that one tenant.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            GRANT UPDATE (name) ON tenants TO eora_provisioner;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            REVOKE UPDATE (name) ON tenants FROM eora_provisioner;
            SQL);
    }
};
