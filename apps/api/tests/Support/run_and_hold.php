<?php

declare(strict_types=1);

/*
 * Run by SpkExecutionTest in a process of its own: starts a run from an SPK line, says so, and keeps its transaction open for a moment, so a
 * start made meanwhile really waits for it. Arguments: tenant, actor, SPK line, seconds to hold.
 */

use App\Modules\Production\Http\ProductionController;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantTransaction;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $tenant, $actor, $line, $seconds] = $argv;
$app->make(TenantTransaction::class)->run(TenantContext::forTenant($tenant, $actor), function () use ($app, $line, $seconds): void {
    $request = Request::create('/api/v1/production/runs', 'POST', ['spkLineId' => $line]);
    $app->instance('request', $request);
    $app->make(ProductionController::class)->open($request);
    echo "started\n";
    usleep((int) ((float) $seconds * 1_000_000));
});
echo "committed\n";
