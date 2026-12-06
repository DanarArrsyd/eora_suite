<?php

declare(strict_types=1);

namespace App\Platform\Demo;

use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantTransaction;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Demo runs through the real endpoints (doc 33 §1.9, doc 34 §1 step 11): each step as the demo account of its role, so
 * validation, authorization, maker-checker and the database guards all apply. The using class provides
 * `$this->transaction` (TenantTransaction) and `$this->hasher` (SecurityHasher).
 *
 * @property-read TenantTransaction $transaction
 */
trait RunsAsDemoRoles
{
    /** The demo tenant's id, or a message telling how to seed it. */
    private function demoTenant(DemoSpec $spec): string
    {
        $tenant = DB::connection('pgsql_provisioner')->selectOne(
            'select tenant_id, status from prov_api.provision_lookup(?, ?)',
            [$spec->code, $this->hasher->hash($spec->code."\n".$spec->email('tenant-admin'))],
        );
        if ($tenant === null || $tenant->status === 'STARTED') {
            throw new RuntimeException("No complete demo tenant {$spec->code}. Run eora:demo:seed --code={$spec->code} first.");
        }

        return (string) $tenant->tenant_id;
    }

    /**
     * One endpoint as $user, as the API runs it for a signed-in request: its validation, authorization and database
     * guards all apply.
     *
     * @param  class-string  $controller
     * @param  array<string, mixed>  $body
     * @param  list<string>  $params
     * @param  array<string, string>  $headers
     * @return array<string, mixed> the response's data
     */
    private function call(string $tenant, string $user, string $controller, string $method, array $body, array $params = [], array $headers = []): array
    {
        $request = Request::create('/demo', 'POST', $body);
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }
        $response = $this->as($tenant, $user, fn () => app($controller)->{$method}($request, ...$params));

        return $response instanceof JsonResponse ? (array) ($response->getData(true)['data'] ?? []) : [];
    }

    /** An endpoint that takes only route parameters (no request body), as $user. */
    private function act(string $tenant, string $user, string $controller, string $method, string ...$params): void
    {
        $this->as($tenant, $user, fn () => app($controller)->{$method}(...$params));
    }

    private function member(string $tenant, string $email): string
    {
        $user = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne(
            "select u.id from users u join memberships m on m.user_id = u.id where u.email_display = ? and m.status = 'ACTIVE'",
            [$email],
        ));

        return $user !== null ? (string) $user->id : throw new RuntimeException("No active demo account {$email}.");
    }

    /** The stock line of the lot at a location type and status, when it holds something. */
    private function lotBalance(string $tenant, string $lot, string $type, string $status): ?string
    {
        $row = $this->system($tenant, fn (EoraPostgresConnection $db) => $db->selectOne(
            'select b.id from stock_balances b join locations l on l.id = b.location_id where b.lot_id = ? and l.location_type = ? and b.stock_status = ? and b.qty > 0
              order by b.qty desc limit 1', [$lot, $type, $status]));

        return $row === null ? null : (string) $row->id;
    }

    /** @param  Closure(EoraPostgresConnection): mixed  $work  runs as $user, as the API does for a signed-in request */
    private function as(string $tenant, string $user, Closure $work): mixed
    {
        return $this->transaction->run(TenantContext::forTenant($tenant, $user), $work, null, 3);
    }

    /** @param  Closure(EoraPostgresConnection): mixed  $work */
    private function system(string $tenant, Closure $work): mixed
    {
        return $this->transaction->run(TenantContext::system($tenant), $work, 'pgsql_provisioner');
    }
}
