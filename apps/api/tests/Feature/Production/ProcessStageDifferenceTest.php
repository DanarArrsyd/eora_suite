<?php

declare(strict_types=1);

use App\Platform\Database\EoraPostgresConnection;
use Illuminate\Database\QueryException;
use Tests\Support\AccessFixtures;
use Tests\Support\TenantFixtures;

/*
 * A22 PR-1 task 4 (doc 58 §4.5, P-16, P-17, D-173 (7)): 1000 blanks, 800 good parts, 150 blanks found of 200. The number is
 * recorded by itself; why may be filled in later and never holds anything up.
 */

function pdFixture(object $test, array $t): array
{
    $f = psFixture($test, $t, [['stepKey' => 'BLANK'], ['stepKey' => 'BEND']]);
    $b = psBlanked($test, $t, $f);

    return $f + $b + ['bend' => psRun($test, $t, $f, 2)->assertCreated()->json('data.id')];
}

it('records 50 missing pieces without a reason, shows them, and takes the reason later', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = pdFixture($this, $t);
    $left = [$f['blankItem'] => [$f['blankLot'], '150']];
    $posted = psPost($this, $f['bend'], $left, ['goodQty' => '800'], 'pd-bend-0001')->assertCreated()->json('data');
    expect($posted['difference'])->toMatchArray(['qty' => '50', 'cause' => null])->and(psStock($t, 'DMO001-BLANK'))->toBe(['MAP-PRS-01 / UNRESTRICTED' => '150']);
    // sent again it answers the same and records nothing twice
    psPost($this, $f['bend'], $left, ['goodQty' => '800'], 'pd-bend-0001')->assertOk()->assertJsonPath('data.difference.qty', '50');
    $list = psDifferences($this, '&filter[causeMissing]=true');
    expect($list)->toHaveCount(1)->and($list[0])->toMatchArray(['date' => $f['today'], 'itemCode' => 'DMO001', 'processName' => 'Blanking (BEND)', 'workOrderCode' => $f['wo']['code'], 'documentCode' => $posted['docNo'],
        'qty' => '50', 'cause' => null, 'causeMissing' => true]);

    // the reason later: the quantity and the stock stay
    $fill = fn (array $body, int $version) => spa($this)->patchJson("/api/v1/production/count-differences/{$list[0]['id']}", $body, ['If-Match' => '"'.$version.'"']);
    $fill(['cause' => 'LOST'], 1)->assertStatus(422)->assertJsonValidationErrors('cause');
    $done = $fill(['cause' => 'PREVIOUS_COUNT', 'note' => 'Counter jumped'], $list[0]['version'])->assertOk()->json('data');
    expect($done)->toMatchArray(['cause' => 'PREVIOUS_COUNT', 'note' => 'Counter jumped', 'causeMissing' => false, 'qty' => '50', 'date' => $f['today']]);
    $fill(['cause' => 'SETUP'], $list[0]['version'])->assertStatus(412);
    expect(psDifferences($this, '&filter[causeMissing]=true'))->toBe([])->and(psDifferences($this))->toHaveCount(1)->and(psStock($t, 'DMO001-BLANK'))->toBe(['MAP-PRS-01 / UNRESTRICTED' => '150']);
    expect(AccessFixtures::run($t, fn (EoraPostgresConnection $db) => (int) $db->selectOne("select count(*) as n from audit_events where action = 'count_difference.explained'")->n))->toBe(1);

    // quality reads it at most, and another tenant never sees it
    rtSwitch($this, $t, 'MAT');
    $fill(['cause' => 'SETUP'], $done['version'])->assertForbidden();
    $u = TenantFixtures::provision();
    AccessFixtures::roles($u);
    rtSwitch($this, $u, 'PRL');
    expect(psDifferences($this))->toBe([]);
    $fill(['cause' => 'SETUP'], $done['version'])->assertNotFound();
})->group('integration', 'production');

it('has no difference when the forgotten pieces are entered as NG, and keeps a reason given at once', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = pdFixture($this, $t);
    psPost($this, $f['bend'], [$f['blankItem'] => [$f['blankLot'], '150']], ['goodQty' => '800', 'ngRejectQty' => '50'], 'pd-ng-0001')->assertCreated()->assertJsonPath('data.difference', null);
    psCloseRun($this, $f['bend']);
    $again = psRun($this, $t, $f, 2)->assertCreated()->json('data.id');
    psPost($this, $again, [$f['blankItem'] => [$f['blankLot'], '0']], ['goodQty' => '140', 'differenceCause' => 'SETUP'], 'pd-ng-0002')->assertCreated()
        ->assertJsonPath('data.difference.qty', '10')->assertJsonPath('data.difference.cause', 'SETUP');
    expect(array_column(psDifferences($this), 'qty'))->toBe(['10']);
})->group('integration', 'production');

it('adds no stock when more pieces are counted than there are (P-17)', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = pdFixture($this, $t);
    psPost($this, $f['bend'], [$f['blankItem'] => [$f['blankLot'], '1050']], ['goodQty' => '10'], 'pd-more-0001')->assertStatus(422)->assertJsonValidationErrors('consumptions.0.qty');
    expect(json_encode(psPost($this, $f['bend'], [$f['blankItem'] => [$f['blankLot'], '1050']], ['goodQty' => '10'], 'pd-more-0002')->json()))->toContain('ask for a stock adjustment');
    // nor at the return, asked or received
    expect(json_encode(psReturn($this, $f, $f['blankItem'], $f['blankLot'], '1050', 'pd-more-ask')->assertStatus(422)->json()))->toContain('ask for a stock adjustment');
    psReturn($this, $f, $f['blankItem'], (string) $f['lot'], '0', 'pd-nothing-there', true)->assertStatus(422)->assertJsonValidationErrors('qty');
    $asked = psReturn($this, $f, $f['blankItem'], $f['blankLot'], '1000', 'pd-more-ask2', true)->assertCreated()->json('data.documentId');
    rtSwitch($this, $t, 'MAT');
    expect(json_encode(psReceiveReturn($this, $f, $asked, '1050', 'pd-more-rec')->assertStatus(422)->json()))->toContain('ask for a stock adjustment');
    rtSwitch($this, $t, 'PRL');
    expect(psStock($t, 'DMO001-BLANK'))->toBe(['MAP-PRS-01 / UNRESTRICTED' => '1000'])->and(psDifferences($this))->toBe([]);
})->group('integration', 'production');

it('takes what the warehouse did not find off the line, so the work order closes; the reason may still be missing', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = pdFixture($this, $t);
    psPost($this, $f['bend'], [$f['blankItem'] => [$f['blankLot'], '200']], ['goodQty' => '800'], 'pd-bend-0002')->assertCreated()->assertJsonPath('data.difference', null);
    psCloseRun($this, $f['bend']);
    psCloseRun($this, $f['blankRun']['id']);
    // material is returned as weighed: only pieces of a process are counted off
    psReturn($this, $f, $f['coil']['id'], $f['lot'], '1', 'pd-ret-coil', true)->assertStatus(422)->assertJsonValidationErrors('nothingLeft');
    psReturn($this, $f, $f['blankItem'], $f['blankLot'], '0', 'pd-ret-zero')->assertStatus(422)->assertJsonValidationErrors('qty');
    $asked = psReturn($this, $f, $f['blankItem'], $f['blankLot'], '150', 'pd-ret-0001', true)->assertCreated()->json('data.documentId');
    rtSwitch($this, $t, 'MAT');
    psReceiveReturn($this, $f, $asked, '150', 'pd-rec-0001')->assertCreated()->assertJsonPath('data.difference.qty', '50');
    psReceiveReturn($this, $f, $asked, '150', 'pd-rec-0001')->assertOk();
    expect(psStock($t, 'DMO001-BLANK'))->toBe(['RM-01 / UNRESTRICTED' => '150']);

    rtSwitch($this, $t, 'PPC');
    expect(array_map(fn (array $d) => [$d['qty'], $d['cause'], $d['processName']], psDifferences($this)))->toBe([['50', null, 'Blanking (BEND)']]);
    $wo = spa($this)->getJson("/api/v1/planning/work-orders/{$f['wo']['id']}")->json('data');
    woAct($this, $wo['id'], 'close', $wo['version'])->assertOk()->assertJsonPath('data.status', 'CLOSED');
    expect(psDifferences($this, '&filter[causeMissing]=true'))->toHaveCount(1);
    // and after the close production still fills it in
    rtSwitch($this, $t, 'PRL');
    $d = psDifferences($this)[0];
    spa($this)->patchJson("/api/v1/production/count-differences/{$d['id']}", ['cause' => 'UNKNOWN'], ['If-Match' => '"'.$d['version'].'"'])->assertOk()->assertJsonPath('data.causeMissing', false);
})->group('integration', 'production');

it('keeps the rest at the line on a partial return, and clears it when none was found', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = pdFixture($this, $t);
    $one = psReturn($this, $f, $f['blankItem'], $f['blankLot'], '300', 'pd-part-0001')->assertCreated()->json('data.documentId');
    rtSwitch($this, $t, 'MAT');
    psReceiveReturn($this, $f, $one, '290', 'pd-part-rec')->assertCreated();
    expect(psStock($t, 'DMO001-BLANK'))->toBe(['MAP-PRS-01 / UNRESTRICTED' => '710', 'RM-01 / UNRESTRICTED' => '290']);
    rtSwitch($this, $t, 'PRL');
    expect(psDifferences($this))->toBe([]);
    $two = psReturn($this, $f, $f['blankItem'], $f['blankLot'], '0', 'pd-none-0001', true)->assertCreated()->json('data.documentId');
    rtSwitch($this, $t, 'MAT');
    psReceiveReturn($this, $f, $two, '0', 'pd-none-rec', ['differenceNote' => 'Red bin'])->assertStatus(422)->assertJsonValidationErrors('differenceCause');
    $listed = fn () => collect(spa($this)->getJson('/api/v1/query/materials.returns')->assertOk()->json('data'))->firstWhere('id', $two);
    // materials sees before receiving it that the rest is taken off
    expect($listed())->toMatchArray(['askedQty' => '0', 'nothingLeft' => true, 'countedAgainstQty' => '710', 'receivedQty' => null]);
    psReceiveReturn($this, $f, $two, '0', 'pd-none-rec', ['differenceCause' => 'UNKNOWN'])->assertCreated();
    // the 710 were not received anywhere, least of all in a virtual location
    expect($listed())->toMatchArray(['receivedQty' => '0', 'differenceQty' => '0', 'toLocationCode' => null]);
    expect(psStock($t, 'DMO001-BLANK'))->toBe(['RM-01 / UNRESTRICTED' => '290']);
    rtSwitch($this, $t, 'PRL');
    expect(array_map(fn (array $d) => [$d['qty'], $d['cause']], psDifferences($this)))->toBe([['710', 'UNKNOWN']]);
})->group('integration', 'production');

it('lets nobody write or change a difference besides its posting and its cause', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = pdFixture($this, $t);
    psPost($this, $f['bend'], [$f['blankItem'] => [$f['blankLot'], '150']], ['goodQty' => '800'], 'pd-sql-0001')->assertCreated();
    $as = fn (string $sql) => fn () => asApp($t, $f['prl']['id'], fn (EoraPostgresConnection $db) => $db->statement($sql));
    expect($as('update count_differences set qty = 1'))->toThrow(QueryException::class, 'permission denied');
    expect($as('delete from count_differences'))->toThrow(QueryException::class, 'permission denied');
    expect($as("update count_differences set cause = 'SETUP', cause_by = created_by, cause_at = now() - interval '1 day'"))->toThrow(QueryException::class, 'names who filled it in');
    expect($as('insert into count_differences (tenant_id, plant_id, document_id, work_order_id, stage_id, item_id, qty) select tenant_id, plant_id, document_id, work_order_id, stage_id, item_id, 5 from count_differences'))
        ->toThrow(QueryException::class, 'with the posting that found it');
})->group('integration', 'production');

it('writes off nothing that came to the line after the count', function () {
    $t = TenantFixtures::provision();
    AccessFixtures::roles($t);
    $f = pdFixture($this, $t);
    $first = psReturn($this, $f, $f['blankItem'], $f['blankLot'], '400', 'pd-late-0001')->assertCreated()->json('data.documentId');
    rtSwitch($this, $t, 'MAT');
    psReceiveReturn($this, $f, $first, '400', 'pd-late-rec')->assertCreated();
    signIn($this, $f['prl'], $t);
    $counted = psReturn($this, $f, $f['blankItem'], $f['blankLot'], '550', 'pd-late-0002', true)->assertCreated()->json('data.documentId');
    // 100 of the same lot come back to the line before the warehouse receives the 550
    rtSwitch($this, $t, 'MAT');
    psIssue($this, $f, [['itemId' => $f['blankItem'], 'lotId' => $f['blankLot'], 'qty' => '100']], 'pd-late-issue')->assertCreated();
    psReceiveReturn($this, $f, $counted, '550', 'pd-late-rec2')->assertStatus(409)->assertJsonPath('code', 'COUNT_OUTDATED');
    expect(psStock($t, 'DMO001-BLANK'))->toBe(['MAP-PRS-01 / UNRESTRICTED' => '700', 'RM-01 / UNRESTRICTED' => '300']);
})->group('integration', 'production');
