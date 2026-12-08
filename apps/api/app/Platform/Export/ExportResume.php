<?php

declare(strict_types=1);

namespace App\Platform\Export;

use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantTransaction;

/**
 * Queues again the exports of a tenant whose queue message is gone — still QUEUED after `$olderThan` seconds, or
 * RUNNING with its lease run out — so a job never stays stuck when Redis lost its queue (a restore, a crash; doc 43).
 * Safe to repeat: an attempt claims the job with a lease and a generation (ExportProcessor), so a duplicate message
 * waits for the live lease or finds the job finished.
 */
final readonly class ExportResume
{
    public function __construct(private TenantTransaction $tx) {}

    /** @return int exports queued again */
    public function resume(string $tenant, int $olderThan): int
    {
        // export jobs are visible to their requester only: read as the system actor, as the file expiry does
        $jobs = $this->tx->run(TenantContext::system($tenant), fn (EoraPostgresConnection $db) => $db->select(
            "select id, requested_by_user from export_jobs
              where (status = 'QUEUED' and updated_at <= now() - make_interval(secs => ?))
                 or (status = 'RUNNING' and (lease_until is null or lease_until < now()))",
            [max(0, $olderThan)],
        ), 'pgsql_provisioner');
        foreach ($jobs as $job) {
            ProcessExport::dispatch($tenant, (string) $job->id, (string) $job->requested_by_user);
        }

        return count($jobs);
    }
}
