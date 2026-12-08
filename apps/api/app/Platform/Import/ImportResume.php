<?php

declare(strict_types=1);

namespace App\Platform\Import;

use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantTransaction;

/**
 * Brings the import jobs of a tenant back to a state someone can act on when their queue message is gone (Redis
 * restarted, a server restore; doc 43): a job whose worker's lease ran out while VALIDATING or COMMITTING is recorded
 * as FAILED (WORKER_LOST, the same as ImportLease::reapIfLost on the next write — the user uploads the file again);
 * a job no worker picked up (RESERVED, or COMMITTING with no lock) for `$olderThan` seconds is queued again, as
 * ImportController::show does when the job is opened. Safe to repeat: workers claim with a lease and a generation.
 */
final readonly class ImportResume
{
    public function __construct(private TenantTransaction $tx) {}

    /** @return array{reaped: int, queued: int} */
    public function resume(string $tenant, int $olderThan): array
    {
        [$reaped, $pending] = $this->tx->run(TenantContext::system($tenant), function (EoraPostgresConnection $db) use ($olderThan): array {
            $reaped = 0;
            foreach ($db->select("select id from import_jobs where status in ('VALIDATING', 'COMMITTING') and lease_until < now()") as $lost) {
                $reaped += ImportLease::reapIfLost($db, (string) $lost->id) ? 1 : 0;
            }

            return [$reaped, $db->select(
                "select id, status, created_by_user, committed_by from import_jobs
                  where status in ('RESERVED', 'COMMITTING') and locked_by is null and updated_at <= now() - make_interval(secs => ?)",
                [max(0, $olderThan)],
            )];
        });
        foreach ($pending as $job) {
            $commit = $job->status === 'COMMITTING';
            ProcessImport::dispatch($tenant, (string) $job->id, $commit ? 'commit' : 'validate', (string) ($commit ? $job->committed_by : $job->created_by_user));
        }

        return ['reaped' => $reaped, 'queued' => count($pending)];
    }
}
