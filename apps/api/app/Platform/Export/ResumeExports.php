<?php

declare(strict_types=1);

namespace App\Platform\Export;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Every 5 minutes (scheduler) and after a server restore (doc 43): queues again the exports whose queue message was lost (ExportResume). */
final class ResumeExports extends Command
{
    protected $signature = 'eora:exports:resume {--older-than=120 : Seconds a QUEUED export may wait for its worker}';

    protected $description = 'Queue again exports whose queue message was lost';

    public function handle(ExportResume $resume): int
    {
        $tenants = array_map(static fn ($r) => (string) $r->tenant_id, DB::connection('pgsql_provisioner')->select('select tenant_id from prov_api.provisioned_tenants()'));
        $queued = 0;
        foreach ($tenants as $tenant) {
            $queued += $resume->resume($tenant, (int) $this->option('older-than'));
        }
        $this->info(sprintf('%d tenant(s) checked; %d export(s) queued again.', count($tenants), $queued));

        return self::SUCCESS;
    }
}
