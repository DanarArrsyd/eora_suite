<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaGuard;
use Tests\Support\SecurityBaseline;

/*
 * Group A — schema guard (doc 25 §5.4, §11; D-056 P-04). Reads the catalog through the migrations owner after
 * `migrate --database=pgsql_owner`; fails the build on any drift from the reviewed baseline.
 */

function owner(): Connection
{
    return DB::connection('pgsql_owner');
}

/** @return list<string> */
function column(string $sql, array $bindings = []): array
{
    return array_map(static fn (object $row): string => (string) array_values((array) $row)[0], owner()->select($sql, $bindings));
}

it('connects to the catalog as the non-superuser migrations owner', function () {
    $row = owner()->selectOne('select current_user as u, r.rolsuper, r.rolbypassrls from pg_roles r where r.rolname = current_user');

    expect($row->u)->toBe(SecurityBaseline::MIGRATIONS_OWNER)
        ->and($row->rolsuper)->toBeFalse()
        ->and($row->rolbypassrls)->toBeFalse();
})->group('integration', 'schema');

it('keeps every EORA role free of superuser, BYPASSRLS, role and database creation', function () {
    $roles = [...SecurityBaseline::RUNTIME_ROLES, ...SecurityBaseline::DEFINER_OWNERS, SecurityBaseline::MIGRATIONS_OWNER];
    $offenders = column(
        'select rolname from pg_roles where rolname = any(?) and (rolsuper or rolbypassrls or rolcreaterole or rolcreatedb or rolreplication)',
        ['{'.implode(',', $roles).'}'],
    );
    $present = column('select rolname from pg_roles where rolname = any(?)', ['{'.implode(',', $roles).'}']);

    expect($offenders)->toBe([])
        ->and($present)->toHaveCount(count($roles));
})->group('integration', 'schema');

it('never lets definer owners log in and always lets runtime roles log in', function () {
    $nologin = column('select rolname from pg_roles where rolname = any(?) and rolcanlogin', ['{'.implode(',', SecurityBaseline::DEFINER_OWNERS).'}']);
    $login = column('select rolname from pg_roles where rolname = any(?) and not rolcanlogin', ['{'.implode(',', SecurityBaseline::RUNTIME_ROLES).'}']);

    expect($nologin)->toBe([])->and($login)->toBe([]);
})->group('integration', 'schema');

it('has no member of the migrations owner or of any definer owner', function () {
    $members = column(
        'select r.rolname || \' <- \' || m.rolname from pg_auth_members am
           join pg_roles r on r.oid = am.roleid join pg_roles m on m.oid = am.member
          where r.rolname = any(?)',
        ['{'.implode(',', [...SecurityBaseline::DEFINER_OWNERS, SecurityBaseline::MIGRATIONS_OWNER]).'}'],
    );

    expect($members)->toBe([]);
})->group('integration', 'schema');

it('keeps the routing-approval definer a member of no role, holding only its own column grants', function () {
    $memberOf = owner()->select("select roleid::regrole::text as role from pg_auth_members where member = 'eora_lifecycle_definer'::regrole");
    expect($memberOf)->toBe([]);

    // least privilege: no table-wide write privilege; column INSERT only on audit_events, column UPDATE only on the
    // approval/validation columns of the versioned records it approves (routing, BOM, map, NW, conversion profile) and
    // routings (the lock)
    $tableWrites = owner()->select(
        "select table_name from information_schema.table_privileges
          where grantee = 'eora_lifecycle_definer' and privilege_type in ('INSERT', 'UPDATE', 'DELETE', 'TRUNCATE')",
    );
    expect($tableWrites)->toBe([]);
    $columnWrites = owner()->select(
        "select distinct privilege_type || ':' || table_name as w from information_schema.column_privileges
          where grantee = 'eora_lifecycle_definer' and privilege_type in ('INSERT', 'UPDATE') order by 1",
    );
    expect(array_column(array_map(fn ($r) => (array) $r, $columnWrites), 'w'))->toBe([
        // D-167: the self-approval record of the Supervisor in single-operator mode
        'INSERT:audit_events', 'INSERT:self_approvals', 'UPDATE:bom_routing_maps', 'UPDATE:bom_versions', 'UPDATE:conversion_profile_versions', 'UPDATE:item_weights',
        'UPDATE:routing_versions', 'UPDATE:routings',
    ]);
})->group('integration', 'schema');

it('grants the provisioner eora_app privileges without SET ROLE', function () {
    $grant = owner()->selectOne(
        "select am.inherit_option, am.set_option from pg_auth_members am
          where am.roleid = 'eora_app'::regrole and am.member = 'eora_provisioner'::regrole",
    );

    expect($grant)->not->toBeNull()
        ->and($grant->inherit_option)->toBeTrue()
        ->and($grant->set_option)->toBeFalse();
})->group('integration', 'schema');

it('lets no runtime role own any object in the database', function () {
    $owned = column(
        "select pg_get_userbyid(owner) || ': ' || kind || ' ' || name from (
            select c.relowner as owner, 'relation' as kind, c.oid::regclass::text as name from pg_class c
            union all select p.proowner, 'function', p.oid::regprocedure::text from pg_proc p
            union all select n.nspowner, 'schema', n.nspname::text from pg_namespace n
            union all select t.typowner, 'type', t.oid::regtype::text from pg_type t
         ) o where pg_get_userbyid(owner) = any(?)",
        ['{'.implode(',', SecurityBaseline::RUNTIME_ROLES).'}'],
    );

    expect($owned)->toBe([]);
})->group('integration', 'schema');

it('hardens runtime roles: no parameter logging and bounded timeouts', function () {
    foreach (SecurityBaseline::RUNTIME_ROLES as $role) {
        $config = column(
            'select unnest(s.setconfig) from pg_db_role_setting s where s.setrole = ?::regrole and s.setdatabase = 0',
            [$role],
        );

        expect($config)->toContain('log_parameter_max_length=0')
            ->toContain('log_parameter_max_length_on_error=0')
            ->toContain('lock_timeout=3s')
            ->toContain('idle_in_transaction_session_timeout=30s');
    }
})->group('integration', 'schema');

it('matches the reviewed SECURITY DEFINER allowlist exactly: signature, owner and EXECUTE grantees', function () {
    ['actual' => $actual, 'expected' => $expected] = SchemaGuard::definers(owner());

    expect($actual)->toBe($expected);
})->group('integration', 'schema');

it('requires an empty search_path, a NOLOGIN definer owner and no PUBLIC execute on every definer', function () {
    $offenders = column(
        "select n.nspname || '.' || p.proname from pg_proc p join pg_namespace n on n.oid = p.pronamespace
           join pg_roles o on o.oid = p.proowner
          where p.prosecdef and n.nspname not in ('pg_catalog', 'information_schema')
            and not exists (select 1 from pg_depend d where d.objid = p.oid and d.deptype = 'e')
            and (o.rolcanlogin or not coalesce(p.proconfig @> array['search_path=\"\"'], false)
                 or has_function_privilege('public', p.oid, 'EXECUTE'))",
    );

    expect($offenders)->toBe([]);
})->group('integration', 'schema');

it('forces RLS on every tenant table with policies that bind tenant_id to the signed context', function () {
    expect(SchemaGuard::tenantPolicyViolations(owner()))->toBe([]);
})->group('integration', 'schema');

it('detects unsafe tenant tables: missing policy, USING (true), unforced RLS (guard self-test)', function () {
    $connection = owner();
    $connection->beginTransaction();

    try {
        $connection->statement('create table public.guard_probe_nopolicy (tenant_id uuid not null)');
        $connection->statement('alter table public.guard_probe_nopolicy enable row level security, force row level security');
        $connection->statement('create table public.guard_probe_open (tenant_id uuid not null)');
        $connection->statement('alter table public.guard_probe_open enable row level security, force row level security');
        $connection->statement('create policy wide_open on public.guard_probe_open using (true)');
        $connection->statement('create table public.guard_probe_unforced (tenant_id uuid not null)');
        $connection->statement('alter table public.guard_probe_unforced enable row level security');

        $violations = SchemaGuard::tenantPolicyViolations($connection);
    } finally {
        $connection->rollBack();
    }

    expect($violations)
        ->toContain('guard_probe_nopolicy: no policy (the table would be unusable or rely on an unreviewed path)')
        ->toContain('guard_probe_open.wide_open: USING does not bind tenant_id to ctx_api.context()')
        ->toContain('guard_probe_open.wide_open: WITH CHECK does not bind tenant_id to ctx_api.context()')
        ->toContain('guard_probe_unforced: row level security not enabled and forced');
})->group('integration', 'schema');

it('gives PUBLIC no privilege on the database or on any EORA schema', function () {
    $public = column(
        "select n.nspname from pg_namespace n, aclexplode(coalesce(n.nspacl, acldefault('n', n.nspowner))) a
          where n.nspname = any(?) and a.grantee = 0",
        ['{'.implode(',', SecurityBaseline::PRIVATE_SCHEMAS).'}'],
    );
    $database = column(
        "select a.privilege_type from pg_database d, aclexplode(coalesce(d.datacl, acldefault('d', d.datdba))) a
          where d.datname = current_database() and a.grantee = 0",
    );

    expect($public)->toBe([])->and($database)->toBe([]);
})->group('integration', 'schema');

it('places the definer-owned schemas under their NOLOGIN owners', function () {
    $owners = owner()->select(
        "select nspname, pg_get_userbyid(nspowner) as owner from pg_namespace
          where nspname in ('auth', 'auth_api', 'prov', 'prov_api', 'outbox_api', 'lifecycle_api', 'ctx', 'ctx_api') order by 1",
    );

    expect(collect($owners)->pluck('owner', 'nspname')->all())->toBe([
        'auth' => 'eora_auth_definer',
        'auth_api' => 'eora_auth_definer',
        'ctx' => 'eora_ctx_verifier',
        'ctx_api' => 'eora_ctx_verifier',
        'lifecycle_api' => 'eora_lifecycle_definer',
        'outbox_api' => 'eora_outbox_definer',
        'prov' => 'eora_prov_definer',
        'prov_api' => 'eora_prov_definer',
    ]);
})->group('integration', 'schema');
