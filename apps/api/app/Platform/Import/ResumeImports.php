<?php

declare(strict_types=1);

namespace App\Platform\Import;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Every 5 minutes (scheduler) and after a server restore (doc 43): records abandoned imports and queues again those no worker picked up (ImportResume). */
final class ResumeImports extends Command
{
    protected $signature = 'eora:imports:resume {--older-than=120 : Seconds a queued import may wait for its worker}';

    protected $description = 'Record abandoned imports as failed and queue again imports whose queue message was lost';

    public function handle(ImportResume $resume): int
    {
        $tenants = array_map(static fn ($r) => (string) $r->tenant_id, DB::connection('pgsql_provisioner')->select('select tenant_id from prov_api.provisioned_tenants()'));
        $reaped = 0;
        $queued = 0;
        foreach ($tenants as $tenant) {
            $done = $resume->resume($tenant, (int) $this->option('older-than'));
            $reaped += $done['reaped'];
            $queued += $done['queued'];
        }
        $this->info(sprintf('%d tenant(s) checked; %d abandoned import(s) recorded as failed, %d queued again.', count($tenants), $reaped, $queued));

        return self::SUCCESS;
    }
}
