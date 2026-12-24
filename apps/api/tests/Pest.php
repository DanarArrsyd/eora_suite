<?php

use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');

require_once __DIR__.'/Support/spa_helpers.php';
require_once __DIR__.'/Support/access_helpers.php';
require_once __DIR__.'/Support/mfa_helpers.php';
require_once __DIR__.'/Support/demo_helpers.php';
require_once __DIR__.'/Support/master_helpers.php';
require_once __DIR__.'/Support/planning_helpers.php';
require_once __DIR__.'/Support/import_helpers.php';
require_once __DIR__.'/Support/inventory_helpers.php';
require_once __DIR__.'/Support/work_order_helpers.php';
require_once __DIR__.'/Support/stage_helpers.php';
require_once __DIR__.'/Support/material_helpers.php';
require_once __DIR__.'/Support/production_helpers.php';
require_once __DIR__.'/Support/spk_helpers.php';
require_once __DIR__.'/Support/quality_helpers.php';
require_once __DIR__.'/Support/mps_helpers.php';
require_once __DIR__.'/Support/warehouse_helpers.php';
require_once __DIR__.'/Support/delivery_helpers.php';
require_once __DIR__.'/Support/demand_helpers.php';
