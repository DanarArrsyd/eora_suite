<?php

declare(strict_types=1);

use App\Modules\Inventory\Application\BalanceVerification;
use App\Modules\Planning\Http\MpsController;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantTransaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/*
 * M5 demo (doc 34 §1 step 11): the plan-to-ship slice and the sheet 25 pcs case through the real endpoints, each step as
 * the demo account of its role; repeated, nothing is done twice; the balances equal the ledger (BR-INV-11).
 */

beforeEach(function () {
    // the import worker steps of eora:demo:master run in-process
    config(['queue.default' => 'sync']);
    Storage::fake('imports');
});

it('runs forecast → MPS → MRP → planned WO → ship and the sheet 25 pcs case closed by two people, once however often it runs', function () {
    $code = demoCode();
    $this->artisan('eora:demo:seed', ['--code' => $code, '--password' => DEMO_PASSWORD])->assertSuccessful();
    $tenant = demoState($code)['tenant'];
    $this->artisan('eora:demo:master', ['--code' => $code])->assertSuccessful();
    $this->artisan('eora:demo:stock', ['--code' => $code])->assertSuccessful();
    $this->artisan('eora:demo:uat-account', ['--code' => $code, '--password' => DEMO_PASSWORD])->assertSuccessful();

    $this->artisan('eora:demo:m5', ['--code' => $code])
        ->expectsOutputToContain('MPS prepared by ppc, approved by csa')
        ->expectsOutputToContain('200 PCS shipped to OEM-A')
        ->expectsOutputToContain('760 good + 5 NG from 79 sheets (T = 790)')
        ->expectsOutputToContain('closed by inventory control (a second person)')
        ->assertSuccessful();
    $this->artisan('eora:demo:m5', ['--code' => $code])->expectsOutputToContain('M5 demo done')->assertSuccessful();

    $state = demoStockRead($tenant,
        "select (select count(*) from sales_order_headers) as orders, (select count(*) from mps_versions where status = 'APPROVED') as mps,
                (select count(*) from work_orders where mrp_order_id is not null) as planned,
                (select string_agg(c.status || ' ' || c.resolution_type, ', ') from recon_cases c where c.case_type = 'VARIANCE_BREACH') as cases,
                (select v.gyv_status || ' ' || trim_scale(v.gyv)::text from variance_results v join recon_cases c on c.variance_result_id = v.id) as gyv,
                (select (c.explained_by <> c.decided_by)::text from recon_cases c where c.case_type = 'VARIANCE_BREACH') as two_people,
                (select trim_scale(m.required_qty)::text from work_order_materials m join work_orders w on w.id = m.work_order_id
                  where w.note = 'Demo M5 sheet 25 pcs') as sheets");
    expect($state)->orders->toBe(1)->mps->toBe(1)->planned->toBe(1)->cases->toBe('CLOSED PROCESS_LOSS_EXPLAINED')->gyv->toBe('FINAL 25')->two_people->toBe('true')
        // 800 plates at 10 a sheet: the WO needs the 80 sheets it was issued
        ->sheets->toBe('80');
    expect(app(BalanceVerification::class)->verify($tenant))->toBe([]);
})->group('integration', 'demo', 'planning');

it('carries on from an MPS draft calculated before the scenario added its demand (Codex on #112)', function () {
    $code = demoCode();
    $this->artisan('eora:demo:seed', ['--code' => $code, '--password' => DEMO_PASSWORD])->assertSuccessful();
    $tenant = demoState($code)['tenant'];
    $this->artisan('eora:demo:master', ['--code' => $code])->assertSuccessful();
    $this->artisan('eora:demo:stock', ['--code' => $code])->assertSuccessful();
    $this->artisan('eora:demo:uat-account', ['--code' => $code, '--password' => DEMO_PASSWORD])->assertSuccessful();
    // the planner left a draft of P1 before any forecast or order existed
    $ids = demoStockRead($tenant, "select (select id from plants where code = 'P1') as plant, (select u.id from users u where u.email_display = 'ppc@{$code}.test') as ppc");
    app(TenantTransaction::class)->run(TenantContext::forTenant($tenant, (string) $ids->ppc),
        fn () => app(MpsController::class)->store(Request::create('/demo', 'POST', ['plantId' => (string) $ids->plant])), null, 3);

    $this->artisan('eora:demo:m5', ['--code' => $code])->expectsOutputToContain('MPS prepared by ppc, approved by csa')->expectsOutputToContain('M5 demo done')->assertSuccessful();
    expect(demoStockRead($tenant, "select count(*) as n from mps_versions where status = 'APPROVED'")->n)->toBe(1);
})->group('integration', 'demo', 'planning');

it('refuses a tenant that was not seeded and any run in production', function () {
    $this->artisan('eora:demo:m5', ['--code' => demoCode()])->expectsOutputToContain('Run eora:demo:seed')->assertFailed();
    $this->app['env'] = 'production';
    $this->artisan('eora:demo:m5')->expectsOutputToContain('never runs in production')->assertFailed();
})->group('integration', 'demo', 'planning');
