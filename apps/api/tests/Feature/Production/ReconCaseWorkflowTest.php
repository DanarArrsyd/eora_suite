<?php

declare(strict_types=1);

use App\Platform\Database\EoraPostgresConnection;
use Illuminate\Database\QueryException;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * M5 step 9b (doc 42 §4, D-145 C-1/C-2/C-3/C-6, M5-D9, BR-REC-04, doc 14 #3): the reconciliation case workflow and
 * the sheet 25 pcs scenario — 79 sheets consumed × 10 = 790, 760 good + 5 NG → GYV 25 pcs (3.16 %), a case at the WO
 * close, explained by the production leader and closed by a second person.
 */

beforeEach(function () {
    $this->t = TenantFixtures::provision(2);
    AccessFixtures::roles($this->t);
});

/** A validated SHEET_V1 profile, 10 parts per sheet, for the WO item from the counted material (the "sheet"). */
function rcSheetProfile(object $test, array $t, array $f): void
{
    rtSwitch($test, $t, 'SUP');
    $v = spa($test)->postJson('/api/v1/planning/conversion-profile-versions', ['itemId' => $f['item']['id'], 'inputItemId' => $f['nut']['id'], 'effectiveFrom' => rtDay($t)])
        ->assertCreated()->json('data');
    $v = patchWith($test, '/api/v1/planning/conversion-profile-versions/'.$v['id'], ['inputs' => [
        'thickness_mm' => ['value' => '1.2', 'unit' => 'mm'], 'width_mm' => ['value' => '300', 'unit' => 'mm'], 'length_mm' => ['value' => '420', 'unit' => 'mm'],
        'density_g_cm3' => ['value' => '7.85', 'unit' => 'g/cm3'], 'blanks_per_sheet' => ['value' => '10', 'unit' => 'blank/sheet'],
        'parts_per_blank' => ['value' => '1', 'unit' => 'pc/blank'], 'setup_sheets' => ['value' => '0', 'unit' => 'sheet'],
    ]], $v['version'])->assertOk()->json('data');
    spa($test)->postJson("/api/v1/planning/conversion-profile-versions/{$v['id']}/actions/submit")->assertOk();
    rtSwitch($test, $t, 'QCS');
    spa($test)->postJson("/api/v1/planning/conversion-profile-versions/{$v['id']}/actions/validate")->assertOk();
}

it('runs the sheet 25 pcs scenario: a FINAL breach opens a case, explained, sent back, explained again and closed by a second person', function () {
    $f = prFixture($this, $this->t);
    $year = substr($f['today'], 0, 4);
    rcSheetProfile($this, $this->t, $f);
    // 200 sheets were issued; 121 are counted back and returned: 79 stay to be consumed
    signIn($this, $f['prl'], $this->t);
    $returned = mfAsk($this, $f, ['itemId' => $f['nut']['id'], 'lotId' => null, 'qty' => '121', 'note' => 'Counted back after the run'], 'rc-return-0001')
        ->assertCreated()->json('data.documentId');
    viFreshLogins($f['prl']);
    signIn($this, $f['mat'], $this->t);
    spa($this)->postJson("/api/v1/inventory/material-returns/{$returned}/receive", ['toLocationId' => $f['rack2'], 'qty' => '121'], ['Idempotency-Key' => 'rc-return-receive'])
        ->assertCreated();
    signIn($this, $f['prl'], $this->t);
    $run = prOpen($this, $f)->assertCreated()->json('data');
    $posted = prPost($this, $f, $run['id'], ['goodQty' => '760', 'ngReworkQty' => '5', 'ngRejectQty' => '0', 'consumptions' => [
        ['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'method' => 'WEIGHED_REMAINING', 'qty' => '0', 'evidence' => 'S-01'],
        ['itemId' => $f['nut']['id'], 'method' => 'COUNTED_REMAINING', 'qty' => '0', 'evidence' => '79 sheets used, none left'],
    ]])->assertCreated()->json('data');
    $run = spa($this)->getJson("/api/v1/production/runs/{$run['id']}")->assertOk()->json('data');
    spa($this)->postJson("/api/v1/production/runs/{$run['id']}/actions/close", [], ['If-Match' => '"'.$run['version'].'"'])->assertOk();
    viFreshLogins($f['prl'], $f['mat']);
    $ppc = rtSwitch($this, $this->t, 'PPC');
    $wo = spa($this)->getJson("/api/v1/planning/work-orders/{$f['wo']['id']}")->assertOk()->json('data');
    woAct($this, $wo['id'], 'close', $wo['version'])->assertOk();
    $result = spa($this)->getJson("/api/v1/query/recon.wo_results?filter[workOrderId]={$f['wo']['id']}")->assertOk()->json('data.0');
    expect([$result['theoreticalQty'], $result['accountedQty'], $result['gyv'], $result['gyvPct'], $result['gyvStatus'], $result['gyvBreach']])
        ->toBe(['790', '765', '25', '3.16', 'FINAL', true]);
    $case = spa($this)->getJson('/api/v1/query/recon.cases?filter[caseType]=VARIANCE_BREACH')->assertOk()->json('data.0');
    expect([$case['code'], $case['status']])->toBe(["RC-P1-{$year}-0001", 'REQUIRED']);
    $act = fn (string $action, array $body, int $version) => spa($this)->postJson("/api/v1/traceability/recon-cases/{$case['id']}/actions/{$action}", $body, ['If-Match' => '"'.$version.'"']);

    // the production leader explains; a loss needs its posted stock adjustment; an operator may not explain
    signIn($this, $f['prl'], $this->t);
    $act('explain', ['resolutionType' => 'ACTUAL_MATERIAL_LOSS_CONFIRMED', 'explanation' => 'Two sheets were scratched'], $case['version'])
        ->assertStatus(422)->assertJsonValidationErrors(['adjustmentDocumentId']);
    $explained = $act('explain', ['resolutionType' => 'PROCESS_LOSS_EXPLAINED', 'explanation' => 'Edge cracks on the first sheets', 'evidence' => 'Photo log P-12'], $case['version'])
        ->assertOk()->assertJsonPath('data.status', 'EXPLAINED')->assertJsonPath('data.explainedById', $f['prl']['id'])
        ->json('data');
    // who explained never decides
    $act('approve', [], $explained['version'])->assertForbidden();

    // the controller sends it back with the reason; the leader explains again; inventory control closes it
    viFreshLogins($f['prl'], $ppc);
    rtSwitch($this, $this->t, 'CSA');
    $back = $act('reject', ['reason' => 'Show the count of the cracked pieces'], $explained['version'])->assertOk()
        ->assertJsonPath('data.status', 'REQUIRED')->assertJsonPath('data.rejectReason', 'Show the count of the cracked pieces')->json('data');
    // a confirmed loss: inventory control writes 1 KG of coil off (two people); the leader picks it from the case's own lookup
    viFreshLogins($f['prl']);
    rtSwitch($this, $this->t, 'INV');
    $adj = adRequest($this, ['plant' => $f['plant'], 'coil' => $f['coil']['id'], 'lotId' => $f['lot'], 'rm1' => $f['rack']],
        ['stockStatus' => 'UNRESTRICTED', 'qty' => '1'], 'rc-adjust-0001')->assertCreated()->json('data.documentId');
    // a stock increase is no write-off: neither offered nor accepted (Codex on #110)
    $plus = adRequest($this, ['plant' => $f['plant'], 'coil' => $f['coil']['id'], 'lotId' => $f['lot'], 'rm1' => $f['rack']],
        ['stockStatus' => 'UNRESTRICTED', 'qty' => '1', 'direction' => 'PLUS', 'reasonCode' => 'FOUND'], 'rc-adjust-plus-0001')->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'CSA');
    adApprove($this, $adj, 'rc-adjust-approve-0001')->assertCreated();
    adApprove($this, $plus, 'rc-adjust-approve-plus-0001')->assertCreated();
    signIn($this, $f['prl'], $this->t);
    spa($this)->getJson("/api/v1/traceability/recon-cases/{$case['id']}/adjustments")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $adj);
    $act('explain', ['resolutionType' => 'ACTUAL_MATERIAL_LOSS_CONFIRMED', 'explanation' => 'Two sheets were scratched', 'adjustmentDocumentId' => $plus], $back['version'])
        ->assertStatus(422)->assertJsonValidationErrors(['adjustmentDocumentId']);
    $loss = $act('explain', ['resolutionType' => 'ACTUAL_MATERIAL_LOSS_CONFIRMED', 'explanation' => 'Two sheets were scratched', 'adjustmentDocumentId' => $adj], $back['version'])
        ->assertOk()->json('data');
    // the write-off is reversed before the decision: the loss cannot be closed on it (Codex on #110)
    viFreshLogins($f['prl']);
    rtSwitch($this, $this->t, 'INV');
    $rv = rvRequest($this, $adj, 'rc-adjust-reverse-0001')->assertCreated()->json('data.documentId');
    rtSwitch($this, $this->t, 'CSA');
    rvApprove($this, $rv, 'rc-adjust-reverse-approve-0001')->assertCreated();
    $act('approve', [], $loss['version'])->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
    $back = $act('reject', ['reason' => 'The write-off was reversed'], $loss['version'])->assertOk()->json('data');
    signIn($this, $f['prl'], $this->t);
    $again = $act('explain', ['resolutionType' => 'PROCESS_LOSS_EXPLAINED', 'explanation' => '25 pieces with edge cracks, scrapped at the press',
        'evidence' => 'Count sheet 7: 25 pcs'], $back['version'])->assertOk()->json('data');
    viFreshLogins($f['prl']);
    rtSwitch($this, $this->t, 'INV');
    // a reversal requested since the FINAL result is not in its status yet: no closing until it is decided (Codex on #110)
    $pending = rvRequest($this, $posted['documentId'], 'rc-posting-reverse-0001')->assertCreated()->json('data.documentId');
    $act('approve', [], $again['version'])->assertStatus(409)->assertJsonPath('code', 'RECON_NOT_FINAL');
    rtSwitch($this, $this->t, 'CSA');
    spa($this)->postJson("/api/v1/inventory/reversals/{$pending}/reject", ['reason' => 'The posting stands'])->assertNoContent();
    rtSwitch($this, $this->t, 'INV');
    $act('approve', [], $again['version'])->assertOk()->assertJsonPath('data.status', 'CLOSED')->assertJsonPath('data.resolutionType', 'PROCESS_LOSS_EXPLAINED');
    // closed is final: no further step
    $act('reject', ['reason' => 'Too late'], $again['version'] + 1)->assertStatus(409);
})->group('integration', 'production', 'recon');

it('closes an unmeasured consumption only as an approved exception, and a variance only on a FINAL result or as one', function () {
    $f = prFixture($this, $this->t);
    $run = prOpen($this, $f)->assertCreated()->json('data');
    prPost($this, $f, $run['id'], ['consumptions' => [
        ['itemId' => $f['coil']['id'], 'lotId' => $f['lot'], 'method' => 'UNMEASURED_BY_DIFFERENCE', 'evidence' => 'Scale broken'],
        ['itemId' => $f['nut']['id'], 'method' => 'COUNTED_REMAINING', 'qty' => '0', 'evidence' => 'Counted'],
    ]])->assertCreated();
    $case = spa($this)->getJson('/api/v1/query/recon.cases?filter[caseType]=UNMEASURED_CONSUMPTION')->assertOk()->json('data.0');
    $act = fn (string $action, array $body, int $version) => spa($this)->postJson("/api/v1/traceability/recon-cases/{$case['id']}/actions/{$action}", $body, ['If-Match' => '"'.$version.'"']);
    $act('explain', ['resolutionType' => 'MEASUREMENT_ERROR', 'explanation' => 'Scale was wrong'], $case['version'])
        ->assertStatus(422)->assertJsonValidationErrors(['resolutionType']);
    $explained = $act('explain', ['resolutionType' => 'APPROVED_EXCEPTION', 'explanation' => 'The scale was out of service the whole shift'], $case['version'])
        ->assertOk()->json('data');
    viFreshLogins($f['prl']);
    rtSwitch($this, $this->t, 'CSA');
    $act('approve', [], $explained['version'])->assertOk()->assertJsonPath('data.status', 'CLOSED');

    // the database holds the same workflow: no skipping a step, no deciding one's own explanation
    $other = AccessFixtures::run($this->t, fn (EoraPostgresConnection $db) => $db->selectOne(
        "select id from recon_cases where case_type = 'UNMEASURED_CONSUMPTION'")->id);
    expect(fn () => asApp($this->t, (string) $f['prl']['id'], fn (EoraPostgresConnection $db) => $db->update(
        "update recon_cases set status = 'REQUIRED', reject_reason = 'reopen' where id = ?", [$other])))->toThrow(QueryException::class);
})->group('integration', 'production', 'recon');
