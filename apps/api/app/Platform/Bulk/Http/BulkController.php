<?php

declare(strict_types=1);

namespace App\Platform\Bulk\Http;

use App\Platform\Auth\Mfa\Mfa;
use App\Platform\Bulk\BulkTargets;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Messages\Message;
use App\Platform\Query\QueryDefinition;
use App\Platform\Query\QueryRunner;
use App\Platform\Security\SecurityEvent;
use App\Platform\Security\SecurityEventRecorder;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Bulk actions (A18, doc 55 D-166).
 *
 * `selection` answers "select all": the rows of the list as the screen asked for it (same filters, search, scope and
 * order through QueryRunner), as explicit ids with their versions and statuses, at most 500 (M-1). `run` takes those ids
 * and versions (never a filter run again, M-3) with an Idempotency-Key and one reason for reasoned actions (M-2); each row
 * runs in its own savepoint through the same route a single action uses, so permissions, scope, state, version, data
 * checks and the second-person rule are the same and a failing row leaves the others (M-3, M-5). One step-up code covers
 * the call. The answer lists every row: done, or why not (M-4).
 */
final class BulkController
{
    public function __construct(private readonly QueryRunner $runner, private readonly Mfa $mfa, private readonly SecurityEventRecorder $security) {}

    /** Every row of the list as filtered, with the record it acts on: `{data: [{id, version, status, rowId, label}], meta: {total, limit}}`. */
    public function selection(Request $request, string $resource): JsonResponse
    {
        $target = BulkTargets::of($resource) ?? throw new NotFoundHttpException;
        $db = $this->db();
        /** @var array<string, mixed> $input */
        $input = $request->query();
        $built = $this->runner->build($db, $this->definition($resource), $input);
        $where = "{$built->where} and {$target['id']} is not null";
        $total = (int) $db->selectOne("select count(*) as n from {$built->from} where {$where}", $built->bindings)->n;
        $rows = $db->select(
            "select {$target['id']} as id, {$target['version']} as version, {$target['status']} as status, {$built->idColumn} as row_id, {$target['label']} as label
               from {$built->from} where {$where} order by {$built->orderBy} limit ?",
            [...$built->bindings, BulkTargets::MAX_ROWS],
        );

        return response()->json([
            // rowId: the list's own row (a routing), when the action acts on another record (its pending version)
            'data' => array_map(static fn ($r) => ['id' => (string) $r->id, 'version' => (int) $r->version, 'status' => (string) $r->status, 'rowId' => (string) $r->row_id, 'label' => (string) $r->label], $rows),
            'meta' => ['total' => $total, 'limit' => BulkTargets::MAX_ROWS],
        ]);
    }

    /**
     * Run `$action` on the listed rows (Idempotency-Key header required): `{rows: [{id, version}], reason?}`. 200 with one
     * result per row, in the order sent; the same key and body answer the stored result again.
     */
    public function run(Request $request, string $resource, string $action): JsonResponse
    {
        $target = BulkTargets::of($resource) ?? throw new NotFoundHttpException;
        $steps = $target['actions'][$action] ?? throw new NotFoundHttpException;
        $reasoned = in_array($action, BulkTargets::REASONED, true);
        $data = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:'.BulkTargets::MAX_ROWS],
            'rows.*.id' => ['required', 'uuid', 'distinct'],
            'rows.*.version' => ['required', 'integer', 'min:1'],
            'reason' => [$reasoned ? 'required' : 'prohibited', 'string', 'min:3', 'max:500'],
        ]);
        $key = (string) $request->header('Idempotency-Key', '');
        if (preg_match('/^[A-Za-z0-9._:-]{8,200}$/', $key) !== 1) {
            throw new DomainProblem(400, 'IDEMPOTENCY_KEY_REQUIRED', 'Idempotency key required', 'Send an Idempotency-Key header (8–200 letters, digits, . _ : -).');
        }
        if (in_array($action, BulkTargets::DECIDING, true)) {
            $this->mfa->requireRecent();
        }
        /** @var list<array{id: string, version: int|string}> $rows */
        $rows = array_values($data['rows']);
        $reason = $reasoned ? trim((string) $data['reason']) : null;
        $db = $this->db();
        $hash = hash('sha256', json_encode([$resource, $action, $rows, $reason], JSON_THROW_ON_ERROR));

        $result = $this->once($db, $key, 'bulk.'.str_replace('_', '.', $action), $hash,
            fn () => $this->each($db, $request, $resource, $target, $steps, $rows, $reason) + ['action' => $action]);

        return response()->json(['data' => $result['response'] + ['replayed' => $result['replayed']]]);
    }

    /**
     * @param  array{table: string, id: string, version: string, status: string, label: string, routes: string, actions: array<string, list<string>>}  $target
     * @param  list<string>  $steps
     * @param  list<array{id: string, version: int|string}>  $rows
     * @return array{done: int, failed: int, results: list<array<string, mixed>>}
     */
    private function each(EoraPostgresConnection $db, Request $request, string $resource, array $target, array $steps, array $rows, ?string $reason): array
    {
        // first what the caller may see in this list at all (its read permissions and plant scopes, as the list shows it):
        // a row outside answers "not found" before anything about it is locked or compared, like a single action (Authorizer)
        $visible = $this->visible($db, $resource, $target, array_map(static fn (array $r) => strtolower($r['id']), $rows));
        $results = [];
        $done = 0;
        foreach ($rows as $row) {
            $id = strtolower($row['id']);
            // each row starts as a single request does: deferred checks wait for the row's end (a release sets them immediate)
            $db->statement('set constraints all deferred');
            // one savepoint per row, released or rolled back by hand: Laravel's nested transactions would leave every row's
            // subtransaction open until commit (one per row, past PostgreSQL's 64 cached per backend)
            $db->statement('savepoint bulk_row');
            try {
                if (! isset($visible[$id])) {
                    throw new DomainProblem(404, 'NOT_FOUND', 'Not found', 'Not found.');
                }
                $version = $this->lockedVersion($db, $target['table'], $id);
                if ($version !== (int) $row['version']) {
                    throw new DomainProblem(412, 'PRECONDITION_FAILED', 'Changed', 'It changed after you selected it. Open it to see what changed.');
                }
                foreach ($steps as $step) {
                    $this->dispatch($request, "{$target['routes']}.{$step}", $id, $version, $reason);
                    $version = $this->lockedVersion($db, $target['table'], $id);
                }
                // this row's deferred database checks run now, inside its savepoint, so a refusal stays with this row
                $db->statement('set constraints all immediate');
                $status = (string) $db->selectOne("select status from {$target['table']} where id = ?", [$id])->status;
                $db->statement('release savepoint bulk_row');
                $results[] = ['id' => $id, 'ok' => true, 'status' => $status];
                $done++;
            } catch (Throwable $e) {
                // a serialization failure, a deadlock or a lost connection is the whole call's: the tenant transaction retries or fails it
                if ($e instanceof DeadlockException
                    || ($e instanceof QueryException && in_array((string) $e->getCode(), ['40001', '40P01', '08006', '57P01'], true))) {
                    throw $e;
                }
                $db->statement('rollback to savepoint bulk_row');
                $db->statement('release savepoint bulk_row');
                $code = self::code($e);
                $results[] = ['id' => $id, 'ok' => false, 'code' => $code, 'message' => self::message($e)];
                $this->recordDenied($request, $resource, $id, $code);
            }
        }

        return ['done' => $done, 'failed' => count($rows) - $done, 'results' => $results];
    }

    /**
     * The target ids of `$ids` the caller reads in the list `$resource` (its view permissions and scopes; 403 FORBIDDEN
     * when it reads none of the list at all).
     *
     * @param  array{table: string, id: string, version: string, status: string, label: string, routes: string, actions: array<string, list<string>>}  $target
     * @param  list<string>  $ids
     * @return array<string, true>
     */
    private function visible(EoraPostgresConnection $db, string $resource, array $target, array $ids): array
    {
        $built = $this->runner->build($db, $this->definition($resource), []);
        $rows = $db->select(
            "select {$target['id']} as id from {$built->from} where {$built->where} and {$target['id']} = any(?::uuid[])",
            [...$built->bindings, '{'.implode(',', $ids).'}'],
        );

        return array_fill_keys(array_map(static fn ($r) => (string) $r->id, $rows), true);
    }

    /** A refused row is denied access like a refused single action: a durable security event (doc 25 §8, T-ISO-01). */
    private function recordDenied(Request $request, string $resource, string $id, string $code): void
    {
        $action = match ($code) {
            'NOT_FOUND' => 'access.not_found',
            'SCOPE_FORBIDDEN' => 'access.scope_forbidden',
            'SOD_VIOLATION' => 'access.sod_violation',
            'FORBIDDEN' => 'access.forbidden',
            default => null,
        };
        if ($action === null) {
            return;
        }
        $correlation = (string) (Context::get('correlation_id') ?? '');
        $this->security->record(new SecurityEvent(
            action: $action,
            resource: $resource,
            requestedId: $id,
            route: (string) ($request->route()?->getName() ?? 'v1.bulk.run'),
            httpStatus: $code === 'NOT_FOUND' ? 404 : 403,
            correlationId: preg_match('/^[A-Za-z0-9_-]{8,64}$/', $correlation) === 1 ? $correlation : null,
        ));
    }

    /**
     * ADR-0014: one key, one call. The stored answer of the same key and body is answered again; another body under the key
     * is 409. Kept in `idempotency_records` with the other commands' keys, so a key is never reused across them.
     *
     * @param  \Closure(): array<string, mixed>  $write
     * @return array{response: array<string, mixed>, replayed: bool}
     */
    private function once(EoraPostgresConnection $db, string $key, string $command, string $hash, \Closure $write): array
    {
        $db->selectOne("select pg_advisory_xact_lock(hashtextextended((select c.tenant from ctx_api.context() c)::text || ':' || ?, 0))", [$key]);
        $stored = $db->selectOne('select command, request_hash, response from idempotency_records where idempotency_key = ?', [$key]);
        if ($stored !== null) {
            if ($stored->command !== $command || $stored->request_hash !== $hash) {
                throw new DomainProblem(409, 'IDEMPOTENCY_KEY_REUSED', 'Idempotency key reused', 'This key was used for another request. Send a new key for a new request.');
            }
            /** @var array<string, mixed> $response */
            $response = json_decode((string) $stored->response, true, flags: JSON_THROW_ON_ERROR);

            return ['response' => $response, 'replayed' => true];
        }
        $response = $write();
        $db->insert(
            'insert into idempotency_records (tenant_id, idempotency_key, command, request_hash, response) values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?::jsonb)',
            [$key, $command, $hash, json_encode($response, JSON_THROW_ON_ERROR)],
        );

        return ['response' => $response, 'replayed' => false];
    }

    private function lockedVersion(EoraPostgresConnection $db, string $table, string $id): int
    {
        // RLS hides another tenant's rows; the action's own route checks the plant scope
        $row = $db->selectOne("select version from {$table} where id = ? for update", [$id])
            ?? throw new DomainProblem(404, 'NOT_FOUND', 'Not found', 'Not found.');

        return (int) $row->version;
    }

    /** Runs one row action through the route a single action uses, with the version it was selected at (If-Match). */
    private function dispatch(Request $request, string $name, string $id, int $version, ?string $reason): void
    {
        $route = Route::getRoutes()->getByName($name) ?? throw new LogicException("Unknown route {$name}.");
        // the row action runs without its own middleware: it must need none beyond this route's (`tenant`); its controller
        // authorizes permission, scope and step-up itself, and the database checks again
        $extra = array_diff($route->gatherMiddleware(), $request->route()?->gatherMiddleware() ?? []);
        if ($extra !== []) {
            throw new LogicException("Route {$name} has middleware the bulk route does not run: ".implode(', ', $extra).'.');
        }
        [$class, $method] = explode('@', $route->getActionName());
        $parameter = $route->parameterNames()[0] ?? throw new LogicException("Route {$name} names no record.");
        $sub = Request::create('/'.str_replace('{'.$parameter.'}', $id, $route->uri()), 'POST', [], $request->cookies->all(), [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_IF_MATCH' => '"'.$version.'"',
        ], json_encode($reason === null ? new \stdClass : ['reason' => $reason], JSON_THROW_ON_ERROR));
        $sub->setUserResolver($request->getUserResolver());
        $sub->setRouteResolver(static fn () => $route);

        $controller = app($class);
        $callable = [$controller, $method];
        if (! is_callable($callable)) {
            throw new LogicException("Route {$name} has no callable action.");
        }
        $response = app()->call($callable, [$parameter => $id, 'request' => $sub]);
        if ($response instanceof Response && $response->getStatusCode() >= 400) {
            throw new DomainProblem($response->getStatusCode(), 'ROW_REFUSED', 'Not done', 'Not done.');
        }
    }

    private static function code(Throwable $e): string
    {
        return match (true) {
            $e instanceof DomainProblem => $e->errorCode,
            $e instanceof ValidationException => 'VALIDATION_FAILED',
            $e instanceof HttpExceptionInterface && $e->getStatusCode() === 404 => 'NOT_FOUND',
            default => 'REFUSED',
        };
    }

    /** What the user reads on the row: the same explanation a single action gives, never SQL. */
    private static function message(Throwable $e): string
    {
        if ($e instanceof DomainProblem) {
            return $e->detail ?? $e->title;
        }
        if ($e instanceof ValidationException) {
            $first = array_values($e->errors())[0][0] ?? null;

            return is_string($first) || $first instanceof Message ? (string) $first : 'Not valid.';
        }
        if ($e instanceof HttpExceptionInterface) {
            return $e->getStatusCode() === 404 ? 'Not found.' : 'Not done.';
        }
        if ($e instanceof QueryException && in_array((string) $e->getCode(), ['42501', '23514'], true)
            && preg_match('/ERROR:\s+([^\n]+?)(?:\s+\(Connection:|\n|$)/', $e->getMessage(), $m) === 1) {
            // the database's own rule, in its words (e.g. "a work order is released by a second person")
            return ucfirst($m[1]).'.';
        }
        if ($e instanceof QueryException) {
            report($e);

            return 'The database refused it.';
        }
        report($e);

        return 'Not done.';
    }

    private function definition(string $resource): QueryDefinition
    {
        /** @var array<string, class-string<QueryDefinition>> $registry */
        $registry = config('eora.queries', []);
        $class = $registry[$resource] ?? throw new NotFoundHttpException;

        return app($class);
    }

    private function db(): EoraPostgresConnection
    {
        $db = DB::connection();

        return $db instanceof EoraPostgresConnection ? $db : throw new LogicException('Bulk actions require the EORA PostgreSQL connection.');
    }
}
