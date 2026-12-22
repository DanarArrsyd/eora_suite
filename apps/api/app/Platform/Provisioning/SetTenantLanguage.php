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
 * Operator command (A14, doc 56 K-4, D-170): the default language of a tenant, for its users who never chose one
 * themselves. A user's own choice is never touched. Audited in that tenant (`tenant.default_locale_changed`).
 */
final class SetTenantLanguage extends Command
{
    use ReadsTextInput;

    protected $signature = 'eora:tenant:language
        {code : Tenant code (as given at provisioning)}
        {locale : en (English) or id (Indonesian)}';

    protected $description = 'Set the default language of a tenant (audited)';

    public function handle(TenantTransaction $transaction, AuditRecorder $audit): int
    {
        $code = trim($this->textArgument('code'));
        $locale = trim($this->textArgument('locale'));
        if (! in_array($locale, ['en', 'id'], true)) {
            $this->error('The language is en (English) or id (Indonesian).');

            return self::INVALID;
        }

        foreach (DB::connection('pgsql_provisioner')->select('select tenant_id from prov_api.provisioned_tenants()') as $row) {
            $tenant = (string) $row->tenant_id;
            $from = $transaction->run(TenantContext::forTenant($tenant, TenantProvisioner::SYSTEM_ACTOR), function (EoraPostgresConnection $db) use ($tenant, $code, $locale, $audit): ?string {
                /** @var stdClass|null $current */
                $current = $db->selectOne('select default_locale from tenants where id = ? and code = ? for update', [$tenant, $code]);
                if ($current === null) {
                    return null;
                }
                $from = (string) $current->default_locale;
                if ($from !== $locale) {
                    $db->update('update tenants set default_locale = ? where id = ?', [$locale, $tenant]);
                    $audit->record($db, 'tenant.default_locale_changed', 'tenant', $tenant, ['defaultLocale' => $from], ['defaultLocale' => $locale], ['tenantCode' => $code, 'via' => 'operator']);
                }

                return $from;
            }, 'pgsql_provisioner');
            if ($from !== null) {
                $this->info($from === $locale ? "The default language of {$code} is already {$locale}." : "Default language of {$code}: {$from} → {$locale}. Users who chose a language keep it.");

                return self::SUCCESS;
            }
        }

        $this->error("No tenant with code {$code}. Use eora:tenant:rename --list to see the codes.");

        return self::FAILURE;
    }
}
