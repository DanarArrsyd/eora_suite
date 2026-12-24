<?php

declare(strict_types=1);

/*
 * Run by ProcessStagePostingTest in a process of its own: posts a production result, says so, and keeps its transaction open for a moment, so a
 * result made meanwhile really waits for it. Arguments: tenant, actor, JSON body, seconds to hold.
 */

use App\Modules\Production\Http\ProductionController;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantTransaction;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $tenant, $actor, $body, $seconds] = $argv;
$app->make(TenantTransaction::class)->run(TenantContext::forTenant($tenant, $actor), function () use ($app, $body, $seconds): void {
    $request = Request::create('/api/v1/production/postings', 'POST', json_decode($body, true, flags: JSON_THROW_ON_ERROR));
    $request->headers->set('Idempotency-Key', 'held-stage-0001');
    $app->instance('request', $request);
    $app->make(ProductionController::class)->post($request);
    echo "posted\n";
    usleep((int) ((float) $seconds * 1_000_000));
});
echo "committed\n";
