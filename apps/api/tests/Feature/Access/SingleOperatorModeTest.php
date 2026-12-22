<?php

declare(strict_types=1);

use App\Platform\Database\EoraPostgresConnection;
use Illuminate\Database\QueryException;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * A19, doc 55, D-167: single-operator mode. While a tenant has it on, the Supervisor (built-in role SUP at tenant scope)
 * approves, releases and posts their own work, recorded as self-approved; every other role still needs a second person,
 * and SoD-06 never moves.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
});

function somSwitch(object $test, bool $enabled, string $reason = 'Owner runs the system alone for now')
{
    return spa($test)->putJson('/api/v1/core/single-operator-mode', ['enabled' => $enabled, 'reason' => $reason]);
}

/** @return list<string> "<subject_type> <subject_id>" recorded as self-approved */
function somNotes(array $t): array
{
    return array_map(static fn ($r) => "{$r->subject_type} {$r->subject_id}", AccessFixtures::run($t, fn (EoraPostgresConnection $db) => $db->select(
        'select subject_type, subject_id from self_approvals order by recorded_at, id',
    )));
}

it('is switched only by a Supervisor of the whole tenant, with a reason, audited and told to admins, SUP and CSA (S-1, S-7)', function () {
    $admin = member($this, $this->t);
    AccessFixtures::grant($this->t, $admin['id'], 'TENANT_ADMIN');
    $checker = member($this, $this->t);
    AccessFixtures::grant($this->t, $checker['id'], 'CSA');

    // CSA, and a Supervisor bound to one plant, may not switch it
    orgUser($this, $this->t, 'CSA');
    spa($this)->getJson('/api/v1/core/single-operator-mode')->assertOk()->assertJsonPath('data.enabled', false)->assertJsonPath('data.canChange', false);
    somSwitch($this, true)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    rtSwitch($this, $this->t, 'SUP', ['PLANT', $this->t['plants'][0]]);
    somSwitch($this, true)->assertForbidden();

    $sup = rtSwitch($this, $this->t, 'SUP');
    somSwitch($this, true, '')->assertStatus(422);
    somSwitch($this, true)->assertOk()->assertJsonPath('data.enabled', true)->assertJsonPath('data.canChange', true)
        ->assertJsonPath('data.reason', 'Owner runs the system alone for now')
        // S-7: the CSA members and the plant Supervisor could check this Supervisor's work (TENANT_ADMIN alone does not count)
        ->assertJsonPath('data.otherCheckers', 3);
    somSwitch($this, true)->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');

    expect(array_column(AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->select(
        "select action from audit_events where entity_type = 'tenant' order by occurred_at",
    )), 'action'))->toBe(['single_operator_mode.enabled']);
    // read as each member: row-level security shows each user only their own inbox
    $told = fn (string $user) => count(asApp($this->t, $user, fn (EoraPostgresConnection $db) => $db->select(
        "select 1 from inbox_notifications where kind = 'access.single_operator_mode'",
    )));
    expect($told($admin['id']))->toBe(1)->and($told($checker['id']))->toBe(1)->and($told($sup['id']))->toBe(0);

    // the database refuses anyone else, even writing the row directly
    expect(fn () => asApp($this->t, $checker['id'], fn (EoraPostgresConnection $db) => $db->insert(
        'insert into single_operator_mode_changes (tenant_id, enabled, reason, changed_by) values (?, false, ?, ?)', [$this->t['tenant'], 'not mine', $checker['id']],
    )))->toThrow(QueryException::class, 'switched by a Supervisor');

    somSwitch($this, false, 'A checker joined')->assertOk()->assertJsonPath('data.enabled', false);
    expect(AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => (int) $db->selectOne('select count(*) as n from single_operator_mode_changes')->n))->toBe(2);
});

it('lets the Supervisor approve their own stock adjustment only while the mode is on, marked self-approved (S-2, S-3)', function () {
    $f = rcFixture($this->t);
    $sup = orgUser($this, $this->t, 'SUP');
    $lot = rcReceive($this, $f)->assertCreated()->json('data.lotId');
    $f['lotId'] = $lot;
    $id = adRequest($this, $f)->assertCreated()->json('data.documentId');

    // off: the second-person rule holds for the Supervisor too
    adApprove($this, $id)->assertForbidden()->assertJsonPath('code', 'SOD_VIOLATION');
    expect(somNotes($this->t))->toBe([]);

    somSwitch($this, true)->assertOk();
    adApprove($this, $id, 'approve-key-0002')->assertCreated();
    expect(somNotes($this->t))->toBe(["inventory_document {$id}"]);
    // S-6: the list to review them
    spa($this)->getJson('/api/v1/query/core.self_approvals')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.subjectType', 'inventory_document')->assertJsonPath('data.0.subjectId', $id)
        ->assertJsonPath('data.0.subjectStatus', 'POSTED')->assertJsonPath('data.0.subjectDetail', 'STOCK_ADJUSTMENT');
    // read inside the reader's plant scopes: inventory control of the other plant sees nothing of this one
    rtSwitch($this, $this->t, 'INV', ['PLANT', $f['plant2']]);
    spa($this)->getJson('/api/v1/query/core.self_approvals')->assertOk()->assertJsonCount(0, 'data');
    rtSwitch($this, $this->t, 'INV', ['PLANT', $f['plant']]);
    spa($this)->getJson('/api/v1/query/core.self_approvals')->assertOk()->assertJsonCount(1, 'data');
    spa($this)->postJson('/api/v1/auth/logout')->assertNoContent();
    signIn($this, $sup, $this->t);
    expect(AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne('select status, requested_by = decided_by as own from inventory_documents where id = ?', [$id])))
        ->status->toBe('POSTED')->own->toBeTrue();
    // switched off: the rule is back for the next request
    somSwitch($this, false, 'A checker joined')->assertOk();
    $next = adRequest($this, $f, [], 'adjust-key-0002')->assertCreated()->json('data.documentId');
    adApprove($this, $next, 'approve-key-0005')->assertForbidden()->assertJsonPath('code', 'SOD_VIOLATION');
});

it('keeps the rule for a Supervisor bound to one plant, and refuses forged self-approvals', function () {
    $f = rcFixture($this->t);
    $sup = orgUser($this, $this->t, 'SUP');
    somSwitch($this, true)->assertOk();
    $plantSup = rtSwitch($this, $this->t, 'SUP', ['PLANT', $f['plant']]);
    $f['lotId'] = rcReceive($this, $f)->assertCreated()->json('data.lotId');
    $id = adRequest($this, $f)->assertCreated()->json('data.documentId');
    adApprove($this, $id)->assertForbidden()->assertJsonPath('code', 'SOD_VIOLATION');

    // nobody writes the record by hand: not another role, and not even the Supervisor to change it afterwards
    expect(fn () => asApp($this->t, $plantSup['id'], fn (EoraPostgresConnection $db) => $db->insert(
        "insert into self_approvals (tenant_id, subject_type, subject_id, actor) values (?, 'inventory_document', ?, ?)", [$this->t['tenant'], $id, $plantSup['id']],
    )))->toThrow(QueryException::class, 'recorded by the Supervisor');
    expect(fn () => asApp($this->t, $sup['id'], fn (EoraPostgresConnection $db) => $db->delete('delete from single_operator_mode_changes')))
        ->toThrow(QueryException::class);
});

it('keeps the second person for every other role while the mode is on (S-4)', function () {
    $f = rcFixture($this->t);
    $sup = orgUser($this, $this->t, 'SUP');
    somSwitch($this, true)->assertOk();
    $f['lotId'] = rcReceive($this, $f)->assertCreated()->json('data.lotId');

    // inventory control holding CSA too: never their own request
    $inv = rtSwitch($this, $this->t, 'INV');
    AccessFixtures::grant($this->t, $inv['id'], 'CSA');
    $id = adRequest($this, $f)->assertCreated()->json('data.documentId');
    adApprove($this, $id)->assertForbidden()->assertJsonPath('code', 'SOD_VIOLATION');

    // a tenant-made role with every permission of the Supervisor is not the Supervisor
    AccessFixtures::run($this->t, function (EoraPostgresConnection $db) {
        $role = (string) $db->selectOne("insert into roles (tenant_id, code, name) values (?, 'OWNER2', 'Like a Supervisor') returning id", [$this->t['tenant']])->id;
        $db->insert("insert into role_permissions (tenant_id, role_id, permission_code) select tenant_id, ?, permission_code from role_permissions where role_id = (select id from roles where code = 'SUP')", [$role]);
    });
    AccessFixtures::grant($this->t, $inv['id'], 'OWNER2');
    adApprove($this, $id, 'approve-key-0003')->assertForbidden()->assertJsonPath('code', 'SOD_VIOLATION');

    // the Supervisor decides it: not their own, nothing recorded as self-approved
    signIn($this, $sup, $this->t);
    adApprove($this, $id, 'approve-key-0004')->assertCreated();
    expect(somNotes($this->t))->toBe([]);
});

it('never lifts SoD-06: the Supervisor still cannot change their own access', function () {
    $sup = orgUser($this, $this->t, 'SUP');
    AccessFixtures::grant($this->t, $sup['id'], 'TENANT_ADMIN');
    somSwitch($this, true)->assertOk();
    spa($this)->postJson('/api/v1/core/role-assignments', grantBody($this->t, $sup['membership'], 'CSA'))
        ->assertForbidden()->assertJsonPath('code', 'SOD_VIOLATION');
});

it('lets the Supervisor approve their own BOM and routing, and release their own work order, while the mode is on (D-128 (2), D-109)', function () {
    $s = woFixture($this, $this->t);
    $sup = rtSwitch($this, $this->t, 'SUP');
    $bom = spa($this)->postJson('/api/v1/planning/bom-versions', ['itemId' => $s['item']['id'], 'effectiveFrom' => rtDay($this->t, 3), 'changeReason' => 'Thinner coil'])
        ->assertCreated()->json('data');
    spa($this)->postJson('/api/v1/planning/bom-versions/'.$bom['id'].'/actions/submit')->assertOk();
    spa($this)->postJson('/api/v1/planning/bom-versions/'.$bom['id'].'/actions/approve')->assertForbidden()->assertJsonPath('code', 'SOD_VIOLATION');

    $wo = woCreate($this, $s)->assertCreated()->json('data');
    $wo = woAct($this, $wo['id'], 'submit', $wo['version'])->assertOk()->json('data');
    woAct($this, $wo['id'], 'release', $wo['version'])->assertForbidden();

    somSwitch($this, true)->assertOk();
    spa($this)->postJson('/api/v1/planning/bom-versions/'.$bom['id'].'/actions/approve')->assertOk()->assertJsonPath('data.status', 'APPROVED');
    woAct($this, $wo['id'], 'release', $wo['version'])->assertOk()->assertJsonPath('data.status', 'RELEASED');

    expect(somNotes($this->t))->toBe(["bom_version {$bom['id']}", "work_order {$wo['id']}"]);
    expect($sup['id'])->not->toBeEmpty();
});

it('lets the Supervisor who reported the output decide its quality while the mode is on, marked self-approved (SoD-01)', function () {
    $f = qcFixture($this, $this->t);
    // the production leader who reported the output is also the Supervisor
    AccessFixtures::grant($this->t, $f['prl']['id'], 'SUP');
    signIn($this, $f['prl'], $this->t);
    qcDispose($this, $f['pending'], [['outcome' => 'RELEASE', 'qty' => '1']])->assertStatus(403)->assertJsonPath('code', 'SOD_VIOLATION');

    somSwitch($this, true)->assertOk();
    $doc = qcDispose($this, $f['pending'], [['outcome' => 'RELEASE', 'qty' => '1']], 'qc-dispose-0002')->assertCreated()->json('data.documentId');
    expect(somNotes($this->t))->toBe(["inventory_document {$doc}"]);
    // a replay posts nothing twice and records nothing twice
    qcDispose($this, $f['pending'], [['outcome' => 'RELEASE', 'qty' => '1']], 'qc-dispose-0002')->assertOk();
    expect(somNotes($this->t))->toHaveCount(1);
})->group('integration', 'quality');

it('routes every second-person check except SoD-06 through the one rule (S-8)', function () {
    $bodies = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => collect($db->select(
        "select p.oid::regprocedure::text as fn, p.prosrc from pg_proc p join pg_namespace n on n.oid = p.pronamespace
          where n.nspname in ('public', 'lifecycle_api') and p.proname like any (array['eora_guard_%', 'eora_check_%', 'approve_%', 'validate_%'])",
    ))->mapWithKeys(fn ($r) => [$r->fn => $r->prosrc])->all());

    $checks = [
        'lifecycle_api.approve_bom_routing_map(uuid)', 'lifecycle_api.approve_bom_version(uuid)', 'lifecycle_api.approve_routing_version(uuid)',
        'lifecycle_api.validate_conversion_profile_version(uuid)', 'lifecycle_api.validate_item_weight(uuid)',
        'eora_guard_inventory_document()', 'eora_guard_inventory_period()', 'eora_guard_material_document()', 'eora_guard_mps_version()',
        'eora_guard_qc_document()', 'eora_check_qc_disposition()', 'eora_guard_recon_case_update()', 'eora_guard_replacement_obligation()',
        'eora_guard_unplanned_report()', 'eora_guard_work_order()',
    ];
    foreach ($checks as $fn) {
        expect($bodies)->toHaveKey($fn);
        expect(str_contains($bodies[$fn], 'eora_note_self_approval') || str_contains($bodies[$fn], 'eora_self_exempt'))->toBeTrue("{$fn} bypasses the one rule");
    }
    // every function refusing "by a second person" or an author is in the list above
    foreach ($bodies as $fn => $body) {
        if (preg_match('/second person|cannot approve it|cannot validate it|never its reporter|never who explained|did not prepare it|does not decide its quality|does not release it/i', $body) === 1) {
            expect($checks)->toContain($fn);
        }
    }
    expect($bodies['eora_guard_role_assignment()'])->not->toContain('eora_self');
});
