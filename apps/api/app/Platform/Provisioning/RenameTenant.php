<?php

declare(strict_types=1);

namespace App\Platform\Provisioning;

use App\Platform\Audit\AuditRecorder;
use App\Platform\Console\ReadsTextInput;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantTransaction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Operator command (A20, doc 55 T-3, D-168): give a tenant a new display name, e.g. the practice tenant
 * "LATIHAN – bukan data asli" once the real data lives in a clean tenant. Only the name changes (the code, the data and
 * the members stay); the change is audited in that tenant (`tenant.renamed`, with the reason). `--list` shows every
 * provisioned tenant's code and name.
 */
final class RenameTenant extends Command
{
    use ReadsTextInput;

    protected $signature = 'eora:tenant:rename
        {code? : Tenant code (as given at provisioning)}
        {name? : New display name (1–200 characters)}
        {--reason= : Why it is renamed (kept in the audit, 3–500 characters)}
        {--list : Show the code and name of every tenant instead}';

    protected $description = 'Rename a tenant (display name only, audited)';

    public function handle(TenantTransaction $transaction, AuditRecorder $audit): int
    {
        $tenants = array_map(static fn ($r) => (string) $r->tenant_id, DB::connection('pgsql_provisioner')->select('select tenant_id from prov_api.provisioned_tenants()'));
        $read = fn (string $tenant): ?stdClass => $transaction->run(
            TenantContext::forTenant($tenant, TenantProvisioner::SYSTEM_ACTOR),
            fn (EoraPostgresConnection $db) => $db->selectOne('select id, code, name, status from tenants where id = ?', [$tenant]),
            'pgsql_provisioner',
        );

        if ((bool) $this->option('list')) {
            $rows = array_values(array_filter(array_map($read, $tenants)));
            $this->table(['Code', 'Name', 'Status'], array_map(static fn ($t) => [$t->code, $t->name, $t->status], $rows));

            return self::SUCCESS;
        }

        $code = trim($this->textArgument('code'));
        $name = trim($this->textArgument('name'));
        $reason = trim($this->textOption('reason'));
        if ($code === '' || $name === '') {
            $this->error('Give the tenant code and the new name, or use --list.');

            return self::INVALID;
        }
        if (preg_match('/\p{Cc}/u', $name.$reason) === 1) {
            $this->error('The name and the reason are one line of text, without control characters.');

            return self::INVALID;
        }
        if (mb_strlen($name) > 200) {
            $this->error('The name is at most 200 characters.');

            return self::INVALID;
        }
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            $this->error('Give --reason (3–500 characters): it is kept in the audit.');

            return self::INVALID;
        }

        foreach ($tenants as $tenant) {
            $current = $read($tenant);
            if ($current === null || $current->code !== $code) {
                continue;
            }
            if ($current->name === $name) {
                $this->info("Tenant {$code} is already named \"{$name}\".");

                return self::SUCCESS;
            }
            // the name it replaces is read under the row lock, in the same transaction as the change and its audit
            $from = $transaction->run(TenantContext::forTenant($tenant, TenantProvisioner::SYSTEM_ACTOR), function (EoraPostgresConnection $db) use ($tenant, $name, $reason, $audit, $code): string {
                $from = (string) $db->selectOne('select name from tenants where id = ? for update', [$tenant])->name;
                $db->update('update tenants set name = ? where id = ?', [$name, $tenant]);
                $audit->record($db, 'tenant.renamed', 'tenant', $tenant, ['name' => $from], ['name' => $name], [
                    'tenantCode' => $code, 'from' => $from, 'to' => $name, 'reason' => $reason, 'via' => 'operator',
                ]);

                return $from;
            }, 'pgsql_provisioner');
            $this->info("Tenant {$code} renamed: \"{$from}\" → \"{$name}\".");

            return self::SUCCESS;
        }

        $this->error("No tenant with code {$code}. Use --list to see the codes.");

        return self::FAILURE;
    }
}
