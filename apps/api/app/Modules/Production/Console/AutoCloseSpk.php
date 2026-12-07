<?php

declare(strict_types=1);

namespace App\Modules\Production\Console;

use App\Modules\Production\Application\SpkAutoClose;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Hourly (scheduler, doc 38 S-6): closes the released SPKs whose production day is over by 24 h, in every tenant. */
final class AutoCloseSpk extends Command
{
    protected $signature = 'eora:spk:auto-close {--tenant= : Close in this tenant id only}';

    protected $description = 'Close released SPKs 24 hours after their production day';

    public function handle(SpkAutoClose $autoClose): int
    {
        $only = $this->option('tenant');
        if (is_string($only) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $only) !== 1) {
            $this->error('The tenant is a lower-case UUID.');

            return self::INVALID;
        }
        $tenants = is_string($only)
            ? [$only]
            : array_map(static fn ($r) => (string) $r->tenant_id, DB::connection('pgsql_provisioner')->select('select tenant_id from prov_api.provisioned_tenants()'));
        $total = 0;
        foreach ($tenants as $tenant) {
            $total += count($autoClose->closeDue($tenant));
        }
        $this->info(sprintf('%d tenant(s) checked; %d SPK(s) closed.', count($tenants), $total));

        return self::SUCCESS;
    }
}
