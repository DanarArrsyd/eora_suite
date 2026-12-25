<?php

declare(strict_types=1);

/*
 * Run by StagePlanningTest in a process of its own: releases a work order, says so, and keeps its transaction open for a moment, so a
 * release made meanwhile really waits for it. Arguments: tenant, actor, work order, its version, seconds to hold.
 */

use App\Modules\Planning\Http\WorkOrderController;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantTransaction;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $tenant, $actor, $wo, $version, $seconds] = $argv;
$app->make(TenantTransaction::class)->run(TenantContext::forTenant($tenant, $actor), function () use ($app, $wo, $version, $seconds): void {
    config(['eora.process_stages' => true]);
    $request = Request::create("/api/v1/planning/work-orders/{$wo}/actions/release", 'POST');
    $request->headers->set('If-Match', '"'.$version.'"');
    $app->instance('request', $request);
    $app->make(WorkOrderController::class)->release($request, $wo);
    echo "released\n";
    usleep((int) ((float) $seconds * 1_000_000));
});
echo "committed\n";
