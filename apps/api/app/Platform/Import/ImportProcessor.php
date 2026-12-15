<?php

declare(strict_types=1);

namespace App\Platform\Import;

use App\Platform\Access\Authorizer;
use App\Platform\Audit\AuditRecorder;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Storage;
use LogicException;
use stdClass;
use Throwable;

/**
 * The worker side of an import job (doc 26 §5, ADR-0017): validation into staging with an error file, then the fenced
 * commit in chunks of 500. Every step is its own tenant transaction as the acting user (RLS applies) and starts with
 * the lease fence; a lost lease stops the worker without writing.
 */
final class ImportProcessor
{
    public const int CHUNK = 500;

    public const string DISK = 'imports';

    public function __construct(
        private readonly TenantTransaction $tx,
        private readonly ImportTemplates $templates,
        private readonly Authorizer $authorizer,
        private readonly AuditRecorder $audit,
    ) {}

    /** RESERVED (or an abandoned VALIDATING) → VALIDATING → VALIDATED, or FAILED for a file that does not fit. */
    public function validate(string $tenant, string $jobId, string $actor, string $worker): void
    {
        $context = TenantContext::forTenant($tenant, $actor);
        $lease = $this->tx->run($context, fn (EoraPostgresConnection $db) => ImportLease::claim($db, $jobId, ['RESERVED', 'VALIDATING'], 'VALIDATING', $worker));
        if ($lease === null) {
            $this->tx->run($context, fn (EoraPostgresConnection $db) => ImportLease::refuseIfBusy($db, $jobId, ['VALIDATING']));

            return;
        }
        $job = $this->tx->run($context, fn (EoraPostgresConnection $db) => $db->selectOne('select * from import_jobs where id = ?', [$jobId]));
        $template = $this->templates->get((string) $job->template);
        $source = $this->download((string) $job->storage_key);
        try {
            $this->stage($context, $lease, $job, $template, $source);
        } catch (LostLease) {
            return;
        } finally {
            @unlink($source);
        }
    }

    /** COMMITTING → COMMITTED: valid rows in fenced chunks; rows that turned invalid since validation are reported. */
    public function commit(string $tenant, string $jobId, string $actor, string $worker): void
    {
        $context = TenantContext::forTenant($tenant, $actor);
        $lease = $this->tx->run($context, fn (EoraPostgresConnection $db) => ImportLease::claim($db, $jobId, ['COMMITTING'], 'COMMITTING', $worker));
        if ($lease === null) {
            $this->tx->run($context, fn (EoraPostgresConnection $db) => ImportLease::refuseIfBusy($db, $jobId, ['COMMITTING']));

            return;
        }
        try {
            $job = $this->tx->run($context, fn (EoraPostgresConnection $db) => $db->selectOne('select * from import_jobs where id = ?', [$jobId]));
            $template = $this->templates->get((string) $job->template);
            if ($template instanceof GroupedTemplate) {
                $this->commitWhole($context, $lease, $job, $template);

                return;
            }
            do {
                $step = $this->commitChunk($context, $lease, $job, $template);
            } while ($step === 'more');
            // rows refused at commit time join the error file
            $errorKey = $this->errorFile($context, $job, array_map(static fn (ImportColumn $c) => $c->header, $template->columns()));
            $this->finish($context, $lease, 'COMMITTING', $step === 'denied'
                ? ['status' => 'FAILED', 'failure_code' => 'NOT_ALLOWED', 'error_file_key' => $errorKey,
                    'failure_detail' => 'The person committing no longer has the permissions to import this template. Rows committed before are kept.']
                : ['status' => 'COMMITTED', 'committed_at' => now()->toIso8601String(), 'error_file_key' => $errorKey],
                $step === 'denied' ? 'import_job.failed' : 'import_job.committed');
        } catch (LostLease) {
            return;
        }
    }

    private function stage(TenantContext $context, ImportLease $lease, stdClass $job, ImportTemplate $template, string $source): void
    {
        $columns = $template->columns();
        $headers = array_map(static fn (ImportColumn $c) => $c->header, $columns);
        try {
            $rows = XlsxFile::rows($source);
            $first = $rows->valid() ? $rows->current() : null;
        } catch (Throwable) {
            $this->fail($context, $lease, 'UNREADABLE_FILE', 'The workbook could not be read. Save it again as .xlsx and upload it.');

            return;
        }
        $found = $first === null ? [] : $first[1];
        $requiredHeaders = array_map(static fn (ImportColumn $c) => strtolower($c->header), array_filter($columns, static fn (ImportColumn $c) => ! $c->headerOptional));
        $found = array_map('strtolower', $found);
        $missing = array_values(array_diff($requiredHeaders, $found));
        $extra = array_values(array_filter(array_diff($found, array_map('strtolower', $headers)), static fn (string $h) => $h !== ''));
        if ($missing !== [] || $extra !== []) {
            $this->fail($context, $lease, 'HEADER_MISMATCH', trim(
                ($missing !== [] ? 'Missing columns: '.implode(', ', $missing).'. ' : '').
                ($extra !== [] ? 'Unknown columns: '.implode(', ', $extra).'. ' : '').
                sprintf('Use the %s template, version %d.', $template->title(), $template->version()),
            ));

            return;
        }
        // D-159: counted before anything is staged, reading no further than one row past the limit
        $max = (int) config('eora.import.max_rows');
        $count = -1; // the header row
        try {
            foreach (XlsxFile::rows($source) as $ignored) {
                if (++$count > $max) {
                    break;
                }
            }
        } catch (Throwable) {
            $this->fail($context, $lease, 'UNREADABLE_FILE', 'The workbook could not be read to the end. Save it again as .xlsx and upload it.');

            return;
        }
        if ($count > $max) {
            $this->fail($context, $lease, 'TOO_MANY_ROWS', sprintf('This file has more than %s rows. Split it into files of at most %s rows and upload them one by one.',
                number_format($max), number_format($max)));

            return;
        }
        // column position of each template header in this file (order may differ)
        $position = [];
        foreach ($headers as $header) {
            $position[$header] = array_search(strtolower($header), $found, true);
        }
        $rows->next();

        $committed = $this->tx->run($context, function (EoraPostgresConnection $db) use ($lease, $job): array {
            $lease->fence($db, 'VALIDATING');
            $db->delete('delete from import_rows where job_id = ?', [$job->id]);
            $done = [];
            foreach ($db->select('select row_no, committed_by_job_id from import_source_rows where root_job_id = ?', [$job->root_job_id]) as $r) {
                $done[(int) $r->row_no] = (string) $r->committed_by_job_id;
            }

            return $done;
        });

        $seen = [];
        $batch = [];
        try {
            while ($rows->valid()) {
                [$rowNo, $values] = $rows->current();
                $row = [];
                foreach ($position as $header => $at) {
                    $row[$header] = $at === false ? '' : ($values[$at] ?? '');
                }
                $batch[] = [$rowNo, $row];
                if (count($batch) >= self::CHUNK) {
                    $this->stageBatch($context, $lease, $job, $template, $committed, $batch, $seen);
                    $batch = [];
                }
                $rows->next();
            }
        } catch (LostLease $e) {
            throw $e;
        } catch (Throwable) {
            $this->fail($context, $lease, 'UNREADABLE_FILE', 'The workbook could not be read to the end. Save it again as .xlsx and upload it.');

            return;
        }
        $this->stageBatch($context, $lease, $job, $template, $committed, $batch, $seen);
        if ($template instanceof GroupedTemplate) {
            // checks that need the whole file (e.g. every BOM line mapped once)
            $this->tx->run($context, function (EoraPostgresConnection $db) use ($lease, $job, $template): void {
                $lease->fence($db, 'VALIDATING');
                foreach ($template->finalize($db, $this->validRows($db, $job)) as $rowNo => $problems) {
                    $this->addErrors($db, $job, $rowNo, $problems);
                }
            });
        }

        $errorKey = $this->errorFile($context, $job, $headers);
        $this->finish($context, $lease, 'VALIDATING', ['status' => 'VALIDATED', 'error_file_key' => $errorKey], 'import_job.validated');
    }

    /**
     * All-or-nothing (D-B2-07, ADR-0017 §7): one fenced transaction re-checks every row against the current data and
     * writes them all, or writes nothing. A job whose rows no longer pass — or that the database refuses — fails as a
     * whole (COMMIT_REFUSED) with the reasons on its rows; uploading the same file again is a retry job. A worker lost
     * inside the transaction leaves nothing behind, so the takeover simply commits everything once (B2-AT-61, 73).
     */
    private function commitWhole(TenantContext $context, ImportLease $lease, stdClass $job, GroupedTemplate $template): void
    {
        $headers = array_map(static fn (ImportColumn $c) => $c->header, $template->columns());
        $reason = null;
        try {
            $outcome = $this->tx->run($context, function (EoraPostgresConnection $db) use ($lease, $job, $template): string {
                $lease->fence($db, 'COMMITTING');
                // an earlier worker committed everything and died before recording it: the job is done, not refused
                if ($db->selectOne('select 1 as ok from import_job_chunks where job_id = ?', [$job->id]) !== null) {
                    return 'done';
                }
                try {
                    $this->authorizer->requireAnywhere($db, 'exchange.import.post', lock: true);
                    $this->authorizer->requireAnywhere($db, $template->targetPermission(), lock: true);
                } catch (DomainProblem) {
                    return 'denied';
                }
                $rows = $this->validRows($db, $job);
                $problems = [];
                $seen = [];
                foreach ($rows as $rowNo => $row) {
                    $found = $template->validate($db, $row, $rowNo, $seen);
                    if ($found !== []) {
                        $problems[$rowNo] = $found;
                    }
                }
                foreach ($template->finalize($db, $rows) as $rowNo => $found) {
                    $problems[$rowNo] = [...($problems[$rowNo] ?? []), ...$found];
                }
                if ($problems !== []) {
                    // nothing is written; only the reasons are kept on their rows
                    foreach ($problems as $rowNo => $found) {
                        $this->addErrors($db, $job, $rowNo, $found);
                    }

                    return 'refused';
                }
                foreach ($template->commitAll($db, $rows) as $rowNo => $id) {
                    $db->insert(
                        'insert into import_source_rows (tenant_id, root_job_id, row_no, committed_by_job_id, claim_generation, entity_ref)
                         values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?)',
                        [$job->root_job_id, $rowNo, $job->id, $lease->generation, $id],
                    );
                    $db->update("update import_rows set status = 'COMMITTED', entity_ref = ? where job_id = ? and row_no = ?", [$id, $job->id, $rowNo]);
                }
                $db->insert(
                    'insert into import_job_chunks (tenant_id, job_id, chunk_no, claim_generation) values ((select c.tenant from ctx_api.context() c), ?, 1, ?)',
                    [$job->id, $lease->generation],
                );

                return 'done';
            });
        } catch (GroupRefused $e) {
            // a group no longer fits once locked (e.g. another job opened a version of it meanwhile): nothing was written
            $outcome = 'refused';
            $reason = $e->getMessage();
        } catch (QueryException $e) {
            // a guard of the database refused the content (e.g. a die no longer linked to the item): nothing was written
            if (! in_array((string) $e->getCode(), ['EO012', 'EO013', '23505', '23503', '23514', '22003', '22001'], true)) {
                throw $e;
            }
            $outcome = 'refused';
            $reason = preg_match('/ERROR:\s+(.+?)(?:\n|\(Connection|$)/', $e->getPrevious()?->getMessage() ?? $e->getMessage(), $m) === 1 ? ucfirst(trim($m[1])).'.' : 'The database refused the import.';
        }
        if ($reason !== null) {
            // the refusal cannot be tied to one row: it stands on every row that was about to be written
            $this->tx->run($context, function (EoraPostgresConnection $db) use ($lease, $job, $reason): void {
                $lease->fence($db, 'COMMITTING');
                $db->update(
                    "update import_rows set status = 'ERROR', errors = errors || ?::jsonb where job_id = ? and status = 'VALID'",
                    [json_encode(["Refused at commit: {$reason}"], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $job->id],
                );
            });
        }
        $errorKey = $this->errorFile($context, $job, $headers);
        $this->finish($context, $lease, 'COMMITTING', match ($outcome) {
            'done' => ['status' => 'COMMITTED', 'committed_at' => now()->toIso8601String(), 'error_file_key' => $errorKey],
            'denied' => ['status' => 'FAILED', 'failure_code' => 'NOT_ALLOWED', 'error_file_key' => $errorKey,
                'failure_detail' => 'The person committing no longer has the permissions to import this template. Nothing was imported.'],
            default => ['status' => 'FAILED', 'failure_code' => 'COMMIT_REFUSED', 'error_file_key' => $errorKey,
                'failure_detail' => trim('Nothing was imported: the file no longer passes against the current data. '.($reason ?? 'See the rows with errors.'))
                    .' Fix it and upload it again.'],
        }, $outcome === 'done' ? 'import_job.committed' : 'import_job.failed');
    }

    /** @return array<int, array<string, string>> the job's VALID rows, row number => row, in file order */
    private function validRows(EoraPostgresConnection $db, stdClass $job): array
    {
        $rows = [];
        foreach ($db->select("select row_no, data from import_rows where job_id = ? and status = 'VALID' order by row_no", [$job->id]) as $r) {
            /** @var array<string, string> $data */
            $data = json_decode((string) $r->data, true, flags: JSON_THROW_ON_ERROR);
            $rows[(int) $r->row_no] = $data;
        }

        return $rows;
    }

    /**
     * Adds problems to a staged row and marks it ERROR.
     *
     * @param  list<string>  $problems
     */
    private function addErrors(EoraPostgresConnection $db, stdClass $job, int $rowNo, array $problems): void
    {
        $db->update(
            "update import_rows set status = 'ERROR', errors = errors || ?::jsonb where job_id = ? and row_no = ?",
            [json_encode($problems, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $job->id, $rowNo],
        );
    }

    /**
     * Validates and stages one batch of rows in its own fenced transaction; rows committed by an earlier job of the same
     * file are staged as SKIPPED.
     *
     * @param  array<int, string>  $committed  row number => job that committed it
     * @param  list<array{0: int, 1: array<string, string>}>  $batch
     * @param  array<string, array<string, int>>  $seen
     */
    private function stageBatch(TenantContext $context, ImportLease $lease, stdClass $job, ImportTemplate $template, array $committed, array $batch, array &$seen): void
    {
        if ($batch === []) {
            return;
        }
        $this->tx->run($context, function (EoraPostgresConnection $db) use (&$seen, $batch, $lease, $job, $template, $committed): void {
            $lease->fence($db, 'VALIDATING');
            $lease->heartbeat($db);
            foreach ($batch as [$rowNo, $row]) {
                if (isset($committed[$rowNo])) {
                    $status = 'SKIPPED';
                    $errors = ["Already imported by job {$committed[$rowNo]}."];
                } else {
                    $errors = $template->validate($db, $row, $rowNo, $seen);
                    $status = $errors === [] ? 'VALID' : 'ERROR';
                }
                $db->insert(
                    'insert into import_rows (tenant_id, job_id, row_no, data, status, errors) values ((select c.tenant from ctx_api.context() c), ?, ?, ?::jsonb, ?, ?::jsonb)',
                    [$job->id, $rowNo, json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $status, json_encode($errors, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
                );
            }
        });
    }

    /**
     * Commits the next chunk of VALID rows: 'more', 'done' when none is left, 'denied' when the committing user lost a
     * permission (checked in every chunk transaction, D-081 — a revocation stops the next chunk).
     */
    private function commitChunk(TenantContext $context, ImportLease $lease, stdClass $job, ImportTemplate $template): string
    {
        return $this->tx->run($context, function (EoraPostgresConnection $db) use ($lease, $job, $template): string {
            $lease->fence($db, 'COMMITTING');
            try {
                $this->authorizer->requireAnywhere($db, 'exchange.import.post', lock: true);
                $this->authorizer->requireAnywhere($db, $template->targetPermission(), lock: true);
            } catch (DomainProblem) {
                return 'denied';
            }
            $lease->heartbeat($db);
            $rows = $db->select("select row_no, data from import_rows where job_id = ? and status = 'VALID' order by row_no limit ".self::CHUNK, [$job->id]);
            if ($rows === []) {
                return 'done';
            }
            $chunk = (int) $db->selectOne('select coalesce(max(chunk_no), 0) + 1 as n from import_job_chunks where job_id = ?', [$job->id])->n;
            foreach ($rows as $r) {
                $rowNo = (int) $r->row_no;
                /** @var array<string, string> $data */
                $data = json_decode((string) $r->data, true, flags: JSON_THROW_ON_ERROR);
                $earlier = $db->selectOne('select committed_by_job_id from import_source_rows where root_job_id = ? and row_no = ?', [$job->root_job_id, $rowNo]);
                if ($earlier !== null) {
                    $this->markRow($db, $job, $rowNo, 'SKIPPED', ["Already imported by job {$earlier->committed_by_job_id}."]);

                    continue;
                }
                $seen = [];
                $errors = $template->validate($db, $data, $rowNo, $seen);
                $id = null;
                if ($errors === []) {
                    try {
                        // savepoint: a row the database refuses (e.g. created on screen meanwhile) fails alone
                        $id = $db->transaction(fn () => $template->commit($db, $data));
                    } catch (QueryException $e) {
                        // a row the database refuses fails alone: duplicate since the check, value out of range, rule
                        $errors = match ((string) $e->getCode()) {
                            '23505' => ['It already exists (created after the file was checked).'],
                            '22003', '22001', '23514' => ['The database refused a value of this row (out of range or not allowed).'],
                            default => throw $e,
                        };
                    }
                }
                if ($id === null) {
                    $this->markRow($db, $job, $rowNo, 'ERROR', $errors);

                    continue;
                }
                // a second commit of the same source row aborts the chunk (UNIQUE root_job_id, row_no)
                $db->insert(
                    'insert into import_source_rows (tenant_id, root_job_id, row_no, committed_by_job_id, claim_generation, entity_ref)
                     values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?)',
                    [$job->root_job_id, $rowNo, $job->id, $lease->generation, $id],
                );
                $db->update("update import_rows set status = 'COMMITTED', entity_ref = ? where job_id = ? and row_no = ?", [$id, $job->id, $rowNo]);
            }
            $db->insert(
                'insert into import_job_chunks (tenant_id, job_id, chunk_no, claim_generation) values ((select c.tenant from ctx_api.context() c), ?, ?, ?)',
                [$job->id, $chunk, $lease->generation],
            );

            return 'more';
        });
    }

    /** @param  list<string>  $errors */
    private function markRow(EoraPostgresConnection $db, stdClass $job, int $rowNo, string $status, array $errors): void
    {
        $db->update('update import_rows set status = ?, errors = ?::jsonb where job_id = ? and row_no = ?', [$status, json_encode($errors, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $job->id, $rowNo]);
    }

    /**
     * Ends the worker's part: counts from staging, the given changes, lock released, audited.
     *
     * @param  array<string, mixed>  $changes  column => value (names are code)
     */
    private function finish(TenantContext $context, ImportLease $lease, string $status, array $changes, string $action): void
    {
        $this->tx->run($context, function (EoraPostgresConnection $db) use ($lease, $status, $changes, $action): void {
            $lease->fence($db, $status);
            $counts = $db->selectOne(
                "select count(*) as total, count(*) filter (where status = 'VALID') as valid, count(*) filter (where status = 'ERROR') as error,
                        count(*) filter (where status = 'SKIPPED') as skipped, count(*) filter (where status = 'COMMITTED') as committed
                   from import_rows where job_id = ?",
                [$lease->jobId],
            );
            $before = (array) $db->selectOne('select * from import_jobs where id = ?', [$lease->jobId]);
            $set = ['total_rows' => (int) $counts->total, 'valid_rows' => (int) $counts->valid, 'error_rows' => (int) $counts->error,
                'skipped_rows' => (int) $counts->skipped, 'committed_rows' => (int) $counts->committed, 'locked_by' => null, 'lease_until' => null] + $changes;
            $sql = implode(', ', array_map(static fn (string $c) => "{$c} = ?", array_keys($set)));
            $db->update("update import_jobs set {$sql} where id = ?", [...array_values($set), $lease->jobId]);
            $after = (array) $db->selectOne('select * from import_jobs where id = ?', [$lease->jobId]);
            $this->audit->record($db, $action, 'import_job', $lease->jobId, $before, $after, [
                'rows' => (int) $counts->total, 'valid' => (int) $counts->valid, 'errors' => (int) $counts->error, 'committed' => (int) $counts->committed,
            ]);
        });
    }

    private function fail(TenantContext $context, ImportLease $lease, string $code, string $detail): void
    {
        $this->finish($context, $lease, 'VALIDATING', ['status' => 'FAILED', 'failure_code' => $code, 'failure_detail' => $detail], 'import_job.failed');
    }

    /**
     * The error rows with their messages as a workbook next to the source file; null when every row is fine.
     *
     * @param  list<string>  $headers
     */
    private function errorFile(TenantContext $context, stdClass $job, array $headers): ?string
    {
        $rows = $this->tx->run($context, fn (EoraPostgresConnection $db) => $db->select(
            "select row_no, data, errors from import_rows where job_id = ? and status = 'ERROR' order by row_no", [$job->id],
        ));
        if ($rows === []) {
            return null;
        }
        $path = tempnam(sys_get_temp_dir(), 'eora-errors-').'.xlsx';
        try {
            XlsxFile::write($path, ['Row', ...$headers, 'Errors'], (function () use ($rows, $headers) {
                foreach ($rows as $r) {
                    /** @var array<string, string> $data */
                    $data = json_decode((string) $r->data, true, flags: JSON_THROW_ON_ERROR);
                    /** @var list<string> $errors */
                    $errors = json_decode((string) $r->errors, true, flags: JSON_THROW_ON_ERROR);
                    yield [(string) $r->row_no, ...array_map(static fn (string $h) => $data[$h] ?? '', $headers), implode(' ', $errors)];
                }
            })());
            $key = dirname((string) $job->storage_key).'/errors.xlsx';
            $stream = fopen($path, 'rb') ?: throw new LogicException('The error file could not be read back.');
            Storage::disk(self::DISK)->writeStream($key, $stream);
            fclose($stream);

            return $key;
        } finally {
            @unlink($path);
        }
    }

    private function download(string $key): string
    {
        $path = tempnam(sys_get_temp_dir(), 'eora-import-');
        $in = Storage::disk(self::DISK)->readStream($key) ?? throw new LogicException("Import file {$key} is missing.");
        $out = fopen($path, 'wb') ?: throw new LogicException('No temporary file for the import.');
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);

        return $path;
    }
}
