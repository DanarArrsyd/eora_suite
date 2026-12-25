<?php

declare(strict_types=1);
use App\Modules\Core\Import\CustomerItemsTemplate;
use App\Modules\Core\Import\CustomersTemplate;
use App\Modules\Core\Import\DieItemsTemplate;
use App\Modules\Core\Import\DiesTemplate;
use App\Modules\Core\Import\ItemsTemplate;
use App\Modules\Core\Import\LocationsTemplate;
use App\Modules\Core\Import\MachinesTemplate;
use App\Modules\Core\Import\MaterialSpecsTemplate;
use App\Modules\Core\Import\SuppliersTemplate;
use App\Modules\Core\Import\UomConversionsTemplate;
use App\Modules\Core\Import\UomsTemplate;
use App\Modules\Core\Import\WarehousesTemplate;
use App\Modules\Core\Import\WorkCentersTemplate;
use App\Modules\Core\Queries\CompaniesQuery;
use App\Modules\Core\Queries\CustomerItemsQuery;
use App\Modules\Core\Queries\CustomersQuery;
use App\Modules\Core\Queries\DieItemsQuery;
use App\Modules\Core\Queries\DiesQuery;
use App\Modules\Core\Queries\ItemsQuery;
use App\Modules\Core\Queries\LocationsQuery;
use App\Modules\Core\Queries\MachinesQuery;
use App\Modules\Core\Queries\PlantsQuery;
use App\Modules\Core\Queries\SuppliersQuery;
use App\Modules\Core\Queries\UomConversionsQuery;
use App\Modules\Core\Queries\UomsQuery;
use App\Modules\Core\Queries\WarehousesQuery;
use App\Modules\Core\Queries\WorkCentersQuery;
use App\Modules\Delivery\Queries\CustomerFindingsQuery;
use App\Modules\Delivery\Queries\CustomerReturnsQuery;
use App\Modules\Delivery\Queries\OpenDemandQuery;
use App\Modules\Delivery\Queries\PicksQuery;
use App\Modules\Delivery\Queries\ShipmentsQuery;
use App\Modules\Demand\Queries\ForecastLinesQuery;
use App\Modules\Demand\Queries\ForecastVersionsQuery;
use App\Modules\Demand\Queries\SalesOrdersQuery;
use App\Modules\Demand\Queries\ScheduleLinesQuery;
use App\Modules\Inventory\Import\OpeningBalancesTemplate;
use App\Modules\Inventory\Queries\AdjustmentsQuery;
use App\Modules\Inventory\Queries\DocumentsQuery;
use App\Modules\Inventory\Queries\InboundScheduleQuery;
use App\Modules\Inventory\Queries\LotsQuery;
use App\Modules\Inventory\Queries\MaterialAtProductionQuery;
use App\Modules\Inventory\Queries\MaterialIssuesQuery;
use App\Modules\Inventory\Queries\MaterialReturnsQuery;
use App\Modules\Inventory\Queries\MovementsQuery;
use App\Modules\Inventory\Queries\OpeningBalanceLinesQuery;
use App\Modules\Inventory\Queries\OpeningBalancesQuery;
use App\Modules\Inventory\Queries\PeriodsQuery;
use App\Modules\Inventory\Queries\ReceiptsQuery;
use App\Modules\Inventory\Queries\ReturnsToSenderQuery;
use App\Modules\Inventory\Queries\ReversalsQuery;
use App\Modules\Inventory\Queries\StockQuery;
use App\Modules\Planning\ControlTower\DeliveryRiskQuery;
use App\Modules\Planning\ControlTower\FgAvailabilityQuery;
use App\Modules\Planning\ControlTower\PartStockDemandQuery;
use App\Modules\Planning\ControlTower\PartStockQuery;
use App\Modules\Planning\ControlTower\WeeklyDemandQuery;
use App\Modules\Planning\ControlTower\WoProgressQuery;
use App\Modules\Planning\Import\BomRoutingMapsTemplate;
use App\Modules\Planning\Import\BomsTemplate;
use App\Modules\Planning\Import\ProcessTypesTemplate;
use App\Modules\Planning\Import\RoutingsTemplate;
use App\Modules\Planning\Queries\BomRoutingMapsQuery;
use App\Modules\Planning\Queries\BomVersionsQuery;
use App\Modules\Planning\Queries\ConversionProfilesQuery;
use App\Modules\Planning\Queries\ConversionProfileVersionsQuery;
use App\Modules\Planning\Queries\ItemWeightsQuery;
use App\Modules\Planning\Queries\MpsVersionsQuery;
use App\Modules\Planning\Queries\MrpRunsQuery;
use App\Modules\Planning\Queries\PlanParametersQuery;
use App\Modules\Planning\Queries\ProcessTypesQuery;
use App\Modules\Planning\Queries\RoutingsQuery;
use App\Modules\Planning\Queries\RoutingVersionsQuery;
use App\Modules\Planning\Queries\WoCloseExceptionsQuery;
use App\Modules\Planning\Queries\WorkOrdersQuery;
use App\Modules\Production\Application\SpkReleasedNotifier;
use App\Modules\Production\Application\UnplannedOutputNotifier;
use App\Modules\Production\Queries\CountDifferencesQuery;
use App\Modules\Production\Queries\ProductionPostingsQuery;
use App\Modules\Production\Queries\ProductionRunsQuery;
use App\Modules\Production\Queries\ReworkOrdersQuery;
use App\Modules\Production\Queries\SpkQuery;
use App\Modules\Production\Queries\UnplannedReportsQuery;
use App\Modules\Quality\Queries\DispositionsQuery;
use App\Modules\Quality\Queries\FgRecallsQuery;
use App\Modules\Traceability\Queries\ReconCasesQuery;
use App\Modules\Traceability\Queries\WorkOrderResultsQuery;
use App\Modules\Warehouse\Queries\FgReceiptsQuery;
use App\Platform\Access\SelfApprovalsQuery;
use App\Platform\Export\ExportJobsQuery;
use App\Platform\Import\ImportJobsQuery;

return [
    /*
     * Signed tenant context (D-055, ADR-0001 Amendment 2, doc 25 §5.5). The API signs a transaction-bound token with
     * this key; PostgreSQL verifies it in ctx_api.context() with the same key (loaded by the database bootstrap).
     * Never logged, never sent to the client.
     */
    'context' => [
        'kid' => env('EORA_CTX_SIGNING_KID', 'kid1'),
        'key' => env('EORA_CTX_SIGNING_KEY'),
        // token lifetime in seconds; must cover the longest request/job transaction (D-B1-11: jobs up to 120 s)
        'ttl' => (int) env('EORA_CTX_TTL', 300),
    ],

    // Two-step sign-in for roles that approve or administer access (A4, D-158). Off only on a development machine or in a
    // test: a production server ignores this setting (App\Platform\Auth\Mfa\Mfa::enforced).
    'mfa_required' => (bool) env('EORA_MFA_REQUIRED', true),

    // A22 (D-173): work orders released from now on keep stock per process. The switch stays until the UAT on the office PC
    // has passed; false releases new work orders as before, those already released keep their processes.
    'process_stages' => (bool) env('EORA_PROCESS_STAGES', true),

    // Public URL of the web app; invitation links point here (the secret travels in the URL fragment).
    'frontend_url' => env('EORA_FRONTEND_URL', env('APP_URL', 'http://localhost:3100')),

    // Server pepper for keyed hashes (ip_hash, user_agent_hash, email_hmac; D-B1-22): 64 hex chars from the secrets
    // manager; rotated yearly (old key kept for lookups when rotation is implemented).
    'pepper' => [
        'key' => env('EORA_PEPPER_KEY'),
    ],

    // Optional per-administrator cap on member invitations + resends per hour (doc 25 §2.4: per-inviter limits live at
    // the HTTP layer). No value is approved yet, so it is off unless set; the database still caps identity creation
    // platform-wide and resends at 5 per membership per 24 h.
    // Reverse proxies / load balancers in front of the API (ADR-0006), exact IPs or CIDRs, comma-separated. Only these hops
    // may set X-Forwarded-*; the client IP used for rate limits and security events is resolved through them. Empty =
    // trust none (the direct peer is the client). Never "*" in production.
    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('EORA_TRUSTED_PROXIES', ''))))),

    // D-B1-06: factory NAT addresses/CIDRs that get the higher per-IP login limit (60/min instead of 20/min), e.g.
    // "203.0.113.10,198.51.100.0/24". Empty by default.
    // an IPv6 client counts by its /64 network (D-159): list the factory's /64, not one address
    'login_nat_allowlist' => array_values(array_filter(array_map('trim', explode(',', (string) env('EORA_LOGIN_NAT_ALLOWLIST', ''))))),

    /*
     | Outbox consumers of business modules (event type => consumer classes), run by the relay once per event after the
     | Platform's own consumers (doc 25 §6.4). The Platform never imports Modules, so modules register here.
     */
    'outbox_consumers' => [
        'production.spk_released' => [SpkReleasedNotifier::class],
        // A15 (D-162): who may review a report hears of it, its reporter hears of the review
        'production.unplanned_reported' => [UnplannedOutputNotifier::class],
        'production.unplanned_reviewed' => [UnplannedOutputNotifier::class],
    ],

    // Query resources (ADR-0008): name => QueryDefinition class, registered by the modules.
    'queries' => [
        'core.companies' => CompaniesQuery::class,
        'core.plants' => PlantsQuery::class,
        'core.warehouses' => WarehousesQuery::class,
        'core.locations' => LocationsQuery::class,
        'core.work_centers' => WorkCentersQuery::class,
        'core.machines' => MachinesQuery::class,
        'core.dies' => DiesQuery::class,
        'core.uoms' => UomsQuery::class,
        'core.items' => ItemsQuery::class,
        'core.uom_conversions' => UomConversionsQuery::class,
        'core.die_items' => DieItemsQuery::class,
        'core.customers' => CustomersQuery::class,
        'core.suppliers' => SuppliersQuery::class,
        'core.customer_items' => CustomerItemsQuery::class,
        // A19, D-167 S-6: the Supervisor's self-approvals in single-operator mode
        'core.self_approvals' => SelfApprovalsQuery::class,
        'planning.process_types' => ProcessTypesQuery::class,
        'planning.routings' => RoutingsQuery::class,
        'planning.routing_versions' => RoutingVersionsQuery::class,
        'planning.bom_versions' => BomVersionsQuery::class,
        'planning.bom_routing_maps' => BomRoutingMapsQuery::class,
        'planning.item_weights' => ItemWeightsQuery::class,
        'planning.conversion_profiles' => ConversionProfilesQuery::class,
        'planning.conversion_profile_versions' => ConversionProfileVersionsQuery::class,
        'inventory.stock' => StockQuery::class,
        // A21 (D-171, doc 57): one row per part, with the kanban columns for readers of demand
        'inventory.part_stock' => PartStockQuery::class,
        'inventory.part_stock_demand' => PartStockDemandQuery::class,
        'inventory.receipts' => ReceiptsQuery::class,
        'inventory.adjustments' => AdjustmentsQuery::class,
        'materials.returns_to_sender' => ReturnsToSenderQuery::class,
        'inventory.opening_balances' => OpeningBalancesQuery::class,
        'inventory.opening_balance_lines' => OpeningBalanceLinesQuery::class,
        'demand.sales_orders' => SalesOrdersQuery::class,
        'demand.schedule_lines' => ScheduleLinesQuery::class,
        'planning.work_orders' => WorkOrdersQuery::class,
        'inventory.lots' => LotsQuery::class,
        'inventory.documents' => DocumentsQuery::class,
        'inventory.movements' => MovementsQuery::class,
        'inventory.reversals' => ReversalsQuery::class,
        'inventory.periods' => PeriodsQuery::class,
        'materials.issues' => MaterialIssuesQuery::class,
        'materials.returns' => MaterialReturnsQuery::class,
        'inventory.material_at_production' => MaterialAtProductionQuery::class,
        'production.runs' => ProductionRunsQuery::class,
        'production.spk' => SpkQuery::class,
        'production.postings' => ProductionPostingsQuery::class,
        // A17 (D-165, doc 54): repair before the final QC
        'production.rework_orders' => ReworkOrdersQuery::class,
        // A22 (D-173): pieces of a process a count did not find
        'production.count_differences' => CountDifferencesQuery::class,
        // A15 (D-162, doc 49): output reported without a work order
        'production.unplanned_reports' => UnplannedReportsQuery::class,
        'recon.cases' => ReconCasesQuery::class,
        'recon.wo_results' => WorkOrderResultsQuery::class,
        'quality.dispositions' => DispositionsQuery::class,
        // A17 PR-2 (D-165, doc 54 W-11): FG pulled back to repair
        'quality.fg_recalls' => FgRecallsQuery::class,
        'warehouse.fg_receipts' => FgReceiptsQuery::class,
        'delivery.schedule_lines' => OpenDemandQuery::class,
        'delivery.picks' => PicksQuery::class,
        'delivery.shipments' => ShipmentsQuery::class,
        // A10 (doc 45): goods back from customers, with their replacement obligation
        'delivery.customer_returns' => CustomerReturnsQuery::class,
        'delivery.customer_findings' => CustomerFindingsQuery::class,
        // M5 step 10 (D-146): the live Control Tower lists
        'ct.weekly_demand' => WeeklyDemandQuery::class,
        'ct.delivery_risk' => DeliveryRiskQuery::class,
        'ct.fg_availability' => FgAvailabilityQuery::class,
        'ct.wo_progress' => WoProgressQuery::class,
        'planning.wo_close_exceptions' => WoCloseExceptionsQuery::class,
        'planning.plan_parameters' => PlanParametersQuery::class,
        'planning.mps_versions' => MpsVersionsQuery::class,
        'planning.mrp_runs' => MrpRunsQuery::class,
        'demand.forecast_versions' => ForecastVersionsQuery::class,
        'demand.forecast_lines' => ForecastLinesQuery::class,
        'materials.inbound_schedule' => InboundScheduleQuery::class,
        'exchange.import_jobs' => ImportJobsQuery::class,
        'exchange.export_jobs' => ExportJobsQuery::class,
    ],

    // Excel import (doc 29 §1.6, ADR-0017, D-081): template code => class (current version each), worker lease
    'import_templates' => [
        'uoms' => UomsTemplate::class,
        'items' => ItemsTemplate::class,
        'material_specs' => MaterialSpecsTemplate::class,
        'uom_conversions' => UomConversionsTemplate::class,
        'customers' => CustomersTemplate::class,
        'customer_items' => CustomerItemsTemplate::class,
        'suppliers' => SuppliersTemplate::class,
        'warehouses' => WarehousesTemplate::class,
        'locations' => LocationsTemplate::class,
        'work_centers' => WorkCentersTemplate::class,
        'machines' => MachinesTemplate::class,
        'dies' => DiesTemplate::class,
        'die_items' => DieItemsTemplate::class,
        'process_types' => ProcessTypesTemplate::class,
        'routings' => RoutingsTemplate::class,
        'boms' => BomsTemplate::class,
        'bom_routing_maps' => BomRoutingMapsTemplate::class,
        'opening_balances' => OpeningBalancesTemplate::class,
    ],
    'import' => [
        'lease_seconds' => (int) env('EORA_IMPORT_LEASE_SECONDS', 300),
        // D-159: data rows per file (doc 20 plans 5,000; a larger file is split by its owner)
        'max_rows' => (int) env('EORA_IMPORT_MAX_ROWS', 20_000),
    ],
    // D-092: queued exports — row limit, signed link lifetime, file lifetime
    'export' => [
        'max_rows' => (int) env('EORA_EXPORT_MAX_ROWS', 100_000),
        // D-159: exports of one user waiting or being written at the same time
        'max_open' => (int) env('EORA_EXPORT_MAX_OPEN', 5),
        'link_minutes' => 15,
        'file_hours' => 24,
    ],

    // D-159: requests of one signed-in user per minute to the tenant endpoints (a screen sends a few at a time)
    'requests_per_minute' => (int) env('EORA_REQUESTS_PER_MINUTE', 600),

    'member_invite_per_hour' => env('EORA_MEMBER_INVITE_PER_HOUR') === null ? null : (int) env('EORA_MEMBER_INVITE_PER_HOUR'),
];
