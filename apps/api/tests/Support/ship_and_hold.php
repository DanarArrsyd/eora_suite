<?php

declare(strict_types=1);

/*
 * Run by KanbanTest and DirectShipmentTest in a process of its own: posts a shipment, says so, and keeps its transaction open for a moment, so a
 * request made meanwhile really waits for it. Arguments: tenant, actor, JSON body, seconds to hold, `direct` for Ship in one act.
 */

use App\Modules\Delivery\Http\DeliveryController;
use App\Modules\Delivery\Http\DirectShipmentController;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantTransaction;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $tenant, $actor, $body, $seconds] = $argv;
$direct = ($argv[5] ?? '') === 'direct';
$app->make(TenantTransaction::class)->run(TenantContext::forTenant($tenant, $actor), function () use ($app, $body, $seconds, $direct): void {
    $request = Request::create('/api/v1/delivery/shipments', 'POST', json_decode($body, true, flags: JSON_THROW_ON_ERROR));
    $request->headers->set('Idempotency-Key', 'held-ship-0001');
    $app->instance('request', $request);
    $direct ? $app->make(DirectShipmentController::class)->store($request) : $app->make(DeliveryController::class)->ship($request);
    echo "posted\n";
    usleep((int) ((float) $seconds * 1_000_000));
});
echo "committed\n";
