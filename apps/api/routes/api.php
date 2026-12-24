<?php

use App\Modules\Core\Http\CalendarController;
use App\Modules\Core\Http\OrgController;
use App\Modules\Core\Http\PartController;
use App\Modules\Core\Http\PartnerController;
use App\Modules\Core\Http\ResourceController;
use App\Modules\Delivery\Http\CustomerReturnController;
use App\Modules\Delivery\Http\DeliveryController;
use App\Modules\Delivery\Http\DirectShipmentController;
use App\Modules\Demand\Http\ForecastController;
use App\Modules\Demand\Http\KanbanController;
use App\Modules\Demand\Http\SalesOrderController;
use App\Modules\Inventory\Http\AdjustmentController;
use App\Modules\Inventory\Http\InboundScheduleController;
use App\Modules\Inventory\Http\LotSplitController;
use App\Modules\Inventory\Http\MaterialFlowController;
use App\Modules\Inventory\Http\OpeningBalanceController;
use App\Modules\Inventory\Http\PeriodController;
use App\Modules\Inventory\Http\ReceiptController;
use App\Modules\Inventory\Http\ReturnToSenderController;
use App\Modules\Inventory\Http\ReversalController;
use App\Modules\Inventory\Http\TransferController;
use App\Modules\Planning\ControlTower\OverviewController;
use App\Modules\Planning\Http\BomController;
use App\Modules\Planning\Http\BomRoutingMapController;
use App\Modules\Planning\Http\ConversionProfileController;
use App\Modules\Planning\Http\DailyRecoveryController;
use App\Modules\Planning\Http\ItemWeightController;
use App\Modules\Planning\Http\MpsController;
use App\Modules\Planning\Http\MrpController;
use App\Modules\Planning\Http\PlanParameterController;
use App\Modules\Planning\Http\RoutingController;
use App\Modules\Planning\Http\WoCloseExceptionController;
use App\Modules\Planning\Http\WorkOrderController;
use App\Modules\Production\Http\CountDifferenceController;
use App\Modules\Production\Http\ProductionController;
use App\Modules\Production\Http\ProductionFloorController;
use App\Modules\Production\Http\ReworkOrderController;
use App\Modules\Production\Http\SpkController;
use App\Modules\Production\Http\UnplannedOutputController;
use App\Modules\Quality\Http\FgRecallController;
use App\Modules\Quality\Http\QualityController;
use App\Modules\Traceability\Http\LotTraceController;
use App\Modules\Traceability\Http\ReconCaseController;
use App\Modules\Traceability\Http\ReconciliationController;
use App\Modules\Warehouse\Http\FgReceiptController;
use App\Platform\Access\Http\AccessController;
use App\Platform\Access\Http\MemberController;
use App\Platform\Access\Http\OperatorModeController;
use App\Platform\Approvals\Http\ApprovalController;
use App\Platform\Auth\Http\AuthController;
use App\Platform\Auth\Http\MfaController;
use App\Platform\Bulk\Http\BulkController;
use App\Platform\Export\ExportController;
use App\Platform\Http\Controllers\HealthController;
use App\Platform\Http\Middleware\InsideServerOnly;
use App\Platform\Import\ImportController;
use App\Platform\Inbox\Http\InboxController;
use App\Platform\ListViews\Http\ListViewController;
use App\Platform\Query\Http\QueryController;
use Illuminate\Support\Facades\Route;

/*
| API v1 (doc 24 §2). Business resources arrive with their slices (doc 11); B0 exposes health only.
*/
Route::prefix('v1')->name('v1.')->group(function (): void {
    Route::get('health', [HealthController::class, 'live'])->name('health.live');
    // D-159: the readiness probe asks the database and Redis; it answers checks inside the server only
    Route::get('health/ready', [HealthController::class, 'ready'])->middleware(InsideServerOnly::class)->name('health.ready');

    // Authentication (doc 25 §4, ADR-0006). Stateful SPA: GET /sanctum/csrf-cookie first, then X-XSRF-TOKEN.
    Route::prefix('auth')->name('auth.')->group(function (): void {
        Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login')->name('login');
        // two-step sign-in (A4, D-158)
        Route::post('mfa/verify', [AuthController::class, 'verifyMfa'])->middleware('throttle:mfa')->name('mfa.verify');
        Route::get('mfa', [MfaController::class, 'show'])->name('mfa.show');
        Route::post('mfa/enrollment', [MfaController::class, 'begin'])->middleware('throttle:mfa')->name('mfa.enrollment.begin');
        Route::post('mfa/enrollment/confirm', [MfaController::class, 'confirm'])->middleware('throttle:mfa')->name('mfa.enrollment.confirm');
        Route::post('mfa/recovery-codes', [MfaController::class, 'recoveryCodes'])->middleware('throttle:mfa')->name('mfa.recovery-codes');
        Route::delete('mfa', [MfaController::class, 'disable'])->middleware('throttle:mfa')->name('mfa.disable');
        Route::post('logout', [AuthController::class, 'logout'])->name('logout');
        Route::get('me', [AuthController::class, 'me'])->name('me');
        Route::post('tenant', [AuthController::class, 'selectTenant'])->name('tenant');
        Route::post('plant', [AuthController::class, 'selectPlant'])->name('plant');
        // the user's own language (A14, D-170)
        Route::post('locale', [AuthController::class, 'selectLocale'])->name('locale');
        Route::post('invitations/accept', [AuthController::class, 'acceptInvitation'])->middleware('throttle:invitation-accept')->name('invitations.accept');
        Route::post('password/forgot', [AuthController::class, 'forgotPassword'])->name('password.forgot');
        Route::post('password/reset', [AuthController::class, 'resetPassword'])->middleware('throttle:invitation-accept')->name('password.reset');
    });

    // Inbox of the signed-in user in the active tenant (doc 07, doc 24 §7).
    Route::middleware('tenant')->group(function (): void {
        Route::get('inbox', [InboxController::class, 'index'])->name('inbox.index');
        Route::post('inbox/read', [InboxController::class, 'markRead'])->name('inbox.read');
    });

    // Saved list views of the signed-in user in the active tenant (EORA-COMPONENT-STANDARDS §4).
    Route::middleware('tenant')->group(function (): void {
        Route::get('list-views', [ListViewController::class, 'index'])->name('list-views.index');
        Route::post('list-views', [ListViewController::class, 'store'])->name('list-views.store');
        Route::delete('list-views/{view}', [ListViewController::class, 'destroy'])->name('list-views.destroy');
    });

    // Who decides a document waiting for a second person (D-129).
    Route::middleware('tenant')->group(function (): void {
        Route::get('approvals/{kind}/{id}', [ApprovalController::class, 'show'])->name('approvals.show');
    });

    // Administration → Users, Roles & Permissions (doc 25 §2.4, §3, §13; doc 18). One TenantTransaction per request.
    Route::prefix('core')->name('core.')->middleware('tenant')->group(function (): void {
        Route::get('roles', [AccessController::class, 'roles'])->name('roles.index');
        Route::get('members', [AccessController::class, 'members'])->name('members.index');
        Route::get('single-operator-mode', [OperatorModeController::class, 'show'])->name('single-operator-mode.show');
        Route::put('single-operator-mode', [OperatorModeController::class, 'update'])->name('single-operator-mode.update');
        Route::post('members/invitations', [MemberController::class, 'invite'])->middleware('throttle:member-invite')->name('members.invite');
        Route::post('members/{membership}/actions/resend-invitation', [MemberController::class, 'resendInvitation'])->middleware('throttle:member-invite')->name('members.resend-invitation');
        Route::post('members/{membership}/actions/reset-mfa', [MemberController::class, 'resetMfa'])->name('members.reset-mfa');
        Route::post('members/{membership}/actions/suspend', [MemberController::class, 'suspend'])->name('members.suspend');
        Route::post('members/{membership}/actions/reactivate', [MemberController::class, 'reactivate'])->name('members.reactivate');
        Route::post('role-assignments', [AccessController::class, 'assign'])->name('role-assignments.store');
        Route::post('role-assignments/{assignment}/actions/revoke', [AccessController::class, 'revoke'])->name('role-assignments.revoke');

        // Master Data → organisation (doc 29 §1.1); lists are the core.* query resources
        Route::post('companies', [OrgController::class, 'storeCompany'])->name('companies.store');
        Route::patch('companies/{company}', [OrgController::class, 'updateCompany'])->name('companies.update');
        // D-150: the company logo printed on documents
        Route::put('companies/{company}/logo', [OrgController::class, 'putCompanyLogo'])->name('companies.logo.update');
        Route::delete('companies/{company}/logo', [OrgController::class, 'deleteCompanyLogo'])->name('companies.logo.destroy');
        Route::get('companies/{company}/logo', [OrgController::class, 'showCompanyLogo'])->name('companies.logo.show');
        Route::post('plants', [OrgController::class, 'storePlant'])->name('plants.store');
        Route::patch('plants/{plant}', [OrgController::class, 'updatePlant'])->name('plants.update');
        Route::post('warehouses', [OrgController::class, 'storeWarehouse'])->name('warehouses.store');
        Route::patch('warehouses/{warehouse}', [OrgController::class, 'updateWarehouse'])->name('warehouses.update');
        // Master Data → Calendars (doc 40, D-142): business calendar versions, exception days, shift calendar versions
        Route::get('plants/{plant}/calendars', [CalendarController::class, 'show'])->name('calendars.show');
        Route::post('plants/{plant}/business-calendars', [CalendarController::class, 'storeBusiness'])->name('business-calendars.store');
        Route::delete('business-calendars/{calendar}', [CalendarController::class, 'destroyBusiness'])->name('business-calendars.destroy');
        Route::post('plants/{plant}/calendar-exceptions', [CalendarController::class, 'storeException'])->name('calendar-exceptions.store');
        Route::patch('calendar-exceptions/{exception}', [CalendarController::class, 'updateException'])->name('calendar-exceptions.update');
        Route::delete('calendar-exceptions/{exception}', [CalendarController::class, 'destroyException'])->name('calendar-exceptions.destroy');
        Route::post('plants/{plant}/shift-calendars', [CalendarController::class, 'storeShifts'])->name('shift-calendars.store');
        Route::delete('shift-calendars/{calendar}', [CalendarController::class, 'destroyShifts'])->name('shift-calendars.destroy');
        Route::post('locations', [OrgController::class, 'storeLocation'])->name('locations.store');
        Route::patch('locations/{location}', [OrgController::class, 'updateLocation'])->name('locations.update');
        Route::post('work-centers', [ResourceController::class, 'storeWorkCenter'])->name('work-centers.store');
        Route::patch('work-centers/{workCenter}', [ResourceController::class, 'updateWorkCenter'])->name('work-centers.update');
        Route::post('machines', [ResourceController::class, 'storeMachine'])->name('machines.store');
        Route::patch('machines/{machine}', [ResourceController::class, 'updateMachine'])->name('machines.update');
        Route::post('dies', [ResourceController::class, 'storeDie'])->name('dies.store');
        Route::patch('dies/{die}', [ResourceController::class, 'updateDie'])->name('dies.update');

        // Master Data → part master (doc 29 §1.2)
        Route::post('uoms', [PartController::class, 'storeUom'])->name('uoms.store');
        Route::patch('uoms/{uom}', [PartController::class, 'updateUom'])->name('uoms.update');
        Route::post('items', [PartController::class, 'storeItem'])->name('items.store');
        Route::patch('items/{item}', [PartController::class, 'updateItem'])->name('items.update');
        Route::put('items/{item}/material-spec', [PartController::class, 'putMaterialSpec'])->name('items.material-spec');
        Route::post('uom-conversions', [PartController::class, 'storeUomConversion'])->name('uom-conversions.store');
        Route::post('die-items', [PartController::class, 'storeDieItem'])->name('die-items.store');
        Route::patch('die-items/{dieItem}', [PartController::class, 'updateDieItem'])->name('die-items.update');

        // Master Data → partners (doc 29 §1.2)
        Route::post('customers', [PartnerController::class, 'storeCustomer'])->name('customers.store');
        Route::patch('customers/{customer}', [PartnerController::class, 'updateCustomer'])->name('customers.update');
        Route::post('suppliers', [PartnerController::class, 'storeSupplier'])->name('suppliers.store');
        Route::patch('suppliers/{supplier}', [PartnerController::class, 'updateSupplier'])->name('suppliers.update');
        Route::post('customer-items', [PartnerController::class, 'storeCustomerItem'])->name('customer-items.store');
        Route::patch('customer-items/{customerItem}', [PartnerController::class, 'updateCustomerItem'])->name('customer-items.update');
    });

    // Master Data → routings (doc 29 §1.3, doc 26 §2.3–§2.4a); lists are the planning.* query resources
    Route::prefix('planning')->name('planning.')->middleware('tenant')->group(function (): void {
        // D-121: planning parameters per item + plant
        Route::post('plan-parameters', [PlanParameterController::class, 'store'])->name('plan-parameters.store');
        Route::patch('plan-parameters/{parameter}', [PlanParameterController::class, 'update'])->name('plan-parameters.update');
        // D-123: master production schedule per plant
        // D-146: Control Tower overview (CT-0), read live
        Route::get('control-tower/overview', [OverviewController::class, 'show'])->name('control-tower.overview');
        Route::get('daily-recovery', [DailyRecoveryController::class, 'index'])->name('daily-recovery.index');
        Route::put('daily-recovery', [DailyRecoveryController::class, 'save'])->name('daily-recovery.save');
        Route::post('daily-recovery/{plan}/actions/create-work-order', [DailyRecoveryController::class, 'createWorkOrder'])->name('daily-recovery.create-work-order');
        Route::post('mps-versions', [MpsController::class, 'store'])->name('mps-versions.store');
        Route::get('mps-versions/{version}', [MpsController::class, 'show'])->name('mps-versions.show');
        Route::post('mps-versions/{version}/actions/recalculate', [MpsController::class, 'recalculate'])->name('mps-versions.recalculate');
        Route::patch('mps-versions/{version}/planned-orders/{order}', [MpsController::class, 'adjust'])->name('mps-versions.planned-orders.update');
        Route::post('mps-versions/{version}/actions/submit', [MpsController::class, 'submit'])->name('mps-versions.submit');
        Route::post('mps-versions/{version}/actions/cancel', [MpsController::class, 'cancel'])->name('mps-versions.cancel');
        Route::post('mps-versions/{version}/actions/return', [MpsController::class, 'returnToDraft'])->name('mps-versions.return');
        Route::post('mps-versions/{version}/actions/approve', [MpsController::class, 'approve'])->name('mps-versions.approve');
        // D-124: MRP runs from the approved MPS
        Route::post('mrp-runs', [MrpController::class, 'store'])->name('mrp-runs.store');
        Route::get('mrp-runs/{run}', [MrpController::class, 'show'])->name('mrp-runs.show');
        // D-125: planned work orders of the latest run → WO Drafts
        Route::post('mrp-runs/{run}/actions/release', [MrpController::class, 'release'])->name('mrp-runs.release');
        Route::post('process-types', [RoutingController::class, 'storeProcessType'])->name('process-types.store');
        Route::patch('process-types/{processType}', [RoutingController::class, 'updateProcessType'])->name('process-types.update');
        Route::post('routings', [RoutingController::class, 'storeRouting'])->name('routings.store');
        Route::patch('routings/{routing}', [RoutingController::class, 'updateRouting'])->name('routings.update');
        Route::post('routings/{routing}/versions', [RoutingController::class, 'storeVersion'])->name('routings.versions.store');
        Route::get('routing-versions/{version}', [RoutingController::class, 'showVersion'])->name('routing-versions.show');
        Route::patch('routing-versions/{version}', [RoutingController::class, 'updateVersion'])->name('routing-versions.update');
        Route::put('routing-versions/{version}/operations', [RoutingController::class, 'putOperations'])->name('routing-versions.operations');
        Route::post('routing-versions/{version}/actions/submit', [RoutingController::class, 'submit'])->name('routing-versions.submit');
        Route::post('routing-versions/{version}/actions/withdraw', [RoutingController::class, 'withdraw'])->name('routing-versions.withdraw');
        Route::post('routing-versions/{version}/actions/reject', [RoutingController::class, 'reject'])->name('routing-versions.reject');
        Route::post('routing-versions/{version}/actions/reopen', [RoutingController::class, 'reopen'])->name('routing-versions.reopen');
        Route::post('routing-versions/{version}/actions/approve', [RoutingController::class, 'approve'])->name('routing-versions.approve');
        // BOMs (doc 29 §1.4, doc 26 §2.5; D-078 any scope) and BOM–routing maps (D-079; routing plant scope)
        Route::post('bom-versions', [BomController::class, 'storeVersion'])->name('bom-versions.store');
        Route::get('bom-versions/{version}', [BomController::class, 'showVersion'])->name('bom-versions.show');
        Route::patch('bom-versions/{version}', [BomController::class, 'updateVersion'])->name('bom-versions.update');
        Route::put('bom-versions/{version}/lines', [BomController::class, 'putLines'])->name('bom-versions.lines');
        Route::post('bom-versions/{version}/actions/submit', [BomController::class, 'submit'])->name('bom-versions.submit');
        Route::post('bom-versions/{version}/actions/withdraw', [BomController::class, 'withdraw'])->name('bom-versions.withdraw');
        Route::post('bom-versions/{version}/actions/reject', [BomController::class, 'reject'])->name('bom-versions.reject');
        Route::post('bom-versions/{version}/actions/reopen', [BomController::class, 'reopen'])->name('bom-versions.reopen');
        Route::post('bom-versions/{version}/actions/approve', [BomController::class, 'approve'])->name('bom-versions.approve');
        Route::post('bom-routing-maps', [BomRoutingMapController::class, 'store'])->name('bom-routing-maps.store');
        Route::get('bom-routing-maps/{map}', [BomRoutingMapController::class, 'show'])->name('bom-routing-maps.show');
        Route::put('bom-routing-maps/{map}/lines', [BomRoutingMapController::class, 'putLines'])->name('bom-routing-maps.lines');
        Route::post('bom-routing-maps/{map}/actions/submit', [BomRoutingMapController::class, 'submit'])->name('bom-routing-maps.submit');
        Route::post('bom-routing-maps/{map}/actions/withdraw', [BomRoutingMapController::class, 'withdraw'])->name('bom-routing-maps.withdraw');
        Route::post('bom-routing-maps/{map}/actions/reject', [BomRoutingMapController::class, 'reject'])->name('bom-routing-maps.reject');
        Route::post('bom-routing-maps/{map}/actions/reopen', [BomRoutingMapController::class, 'reopen'])->name('bom-routing-maps.reopen');
        Route::post('bom-routing-maps/{map}/actions/approve', [BomRoutingMapController::class, 'approve'])->name('bom-routing-maps.approve');

        // Work Orders outside MPS (doc 33 §1.2, D-109, G-MPS-6): drafted by PPC, released by a second person
        Route::post('work-orders', [WorkOrderController::class, 'store'])->name('work-orders.store');
        Route::get('work-orders/{order}', [WorkOrderController::class, 'show'])->name('work-orders.show');
        Route::patch('work-orders/{order}', [WorkOrderController::class, 'updateDraft'])->name('work-orders.update');
        Route::post('work-orders/{order}/actions/submit', [WorkOrderController::class, 'submit'])->name('work-orders.submit');
        Route::post('work-orders/{order}/actions/withdraw', [WorkOrderController::class, 'withdraw'])->name('work-orders.withdraw');
        Route::post('work-orders/{order}/actions/return', [WorkOrderController::class, 'returnToDraft'])->name('work-orders.return');
        Route::post('work-orders/{order}/actions/release', [WorkOrderController::class, 'release'])->name('work-orders.release');
        Route::post('work-orders/{order}/actions/cancel', [WorkOrderController::class, 'cancel'])->name('work-orders.cancel');
        // D-117: close, and the close exception for material left at production (PPC asks, CSA/INV decides)
        Route::post('work-orders/{order}/actions/close', [WorkOrderController::class, 'close'])->name('work-orders.close');
        Route::post('work-orders/{order}/close-exceptions', [WoCloseExceptionController::class, 'store'])->name('work-orders.close-exceptions.store');
        Route::post('wo-close-exceptions/{exception}/approve', [WoCloseExceptionController::class, 'approve'])->name('wo-close-exceptions.approve');
        Route::post('wo-close-exceptions/{exception}/reject', [WoCloseExceptionController::class, 'reject'])->name('wo-close-exceptions.reject');

        // Conversion data (doc 29 §1.5, D-080; tenant-wide, master.conversion.*): net weights and conversion profiles
        Route::post('item-weights', [ItemWeightController::class, 'store'])->name('item-weights.store');
        Route::get('item-weights/{weight}', [ItemWeightController::class, 'show'])->name('item-weights.show');
        Route::patch('item-weights/{weight}', [ItemWeightController::class, 'updateWeight'])->name('item-weights.update');
        Route::post('item-weights/{weight}/actions/submit', [ItemWeightController::class, 'submit'])->name('item-weights.submit');
        Route::post('item-weights/{weight}/actions/withdraw', [ItemWeightController::class, 'withdraw'])->name('item-weights.withdraw');
        Route::post('item-weights/{weight}/actions/reject', [ItemWeightController::class, 'reject'])->name('item-weights.reject');
        Route::post('item-weights/{weight}/actions/reopen', [ItemWeightController::class, 'reopen'])->name('item-weights.reopen');
        Route::post('item-weights/{weight}/actions/validate', [ItemWeightController::class, 'validate'])->name('item-weights.validate');
        Route::post('item-weights/{weight}/actions/retire', [ItemWeightController::class, 'retire'])->name('item-weights.retire');
        Route::get('conversion-formulas', [ConversionProfileController::class, 'formulas'])->name('conversion-formulas.index');
        Route::patch('conversion-profiles/{profile}', [ConversionProfileController::class, 'updateProfile'])->name('conversion-profiles.update');
        Route::post('conversion-profile-versions', [ConversionProfileController::class, 'storeVersion'])->name('conversion-profile-versions.store');
        Route::get('conversion-profile-versions/{version}', [ConversionProfileController::class, 'showVersion'])->name('conversion-profile-versions.show');
        Route::patch('conversion-profile-versions/{version}', [ConversionProfileController::class, 'updateVersion'])->name('conversion-profile-versions.update');
        Route::post('conversion-profile-versions/{version}/actions/submit', [ConversionProfileController::class, 'submit'])->name('conversion-profile-versions.submit');
        Route::post('conversion-profile-versions/{version}/actions/withdraw', [ConversionProfileController::class, 'withdraw'])->name('conversion-profile-versions.withdraw');
        Route::post('conversion-profile-versions/{version}/actions/reject', [ConversionProfileController::class, 'reject'])->name('conversion-profile-versions.reject');
        Route::post('conversion-profile-versions/{version}/actions/reopen', [ConversionProfileController::class, 'reopen'])->name('conversion-profile-versions.reopen');
        Route::post('conversion-profile-versions/{version}/actions/validate', [ConversionProfileController::class, 'validate'])->name('conversion-profile-versions.validate');
        Route::post('conversion-profile-versions/{version}/actions/retire', [ConversionProfileController::class, 'retire'])->name('conversion-profile-versions.retire');
    });

    // the kanban of a month (D-171): target quantities, safe to repeat after a deadlock with a shipment (ADR-0014 §3)
    Route::post('demand/kanban', [KanbanController::class, 'save'])->middleware('tenant:retry')->name('demand.kanban.save');

    // Sales Orders (doc 33 §1.1, D-107): drafts edited by PPC, confirmed into FIRM schedule lines; changes after that add or cancel
    Route::prefix('demand')->name('demand.')->middleware('tenant')->group(function (): void {
        Route::post('sales-orders', [SalesOrderController::class, 'store'])->name('sales-orders.store');
        Route::get('sales-orders/{order}', [SalesOrderController::class, 'show'])->name('sales-orders.show');
        Route::patch('sales-orders/{order}', [SalesOrderController::class, 'updateNote'])->name('sales-orders.update');
        Route::put('sales-orders/{order}/lines', [SalesOrderController::class, 'putLines'])->name('sales-orders.lines');
        Route::post('sales-orders/{order}/actions/confirm', [SalesOrderController::class, 'confirm'])->name('sales-orders.confirm');
        Route::post('sales-orders/{order}/actions/cancel', [SalesOrderController::class, 'cancel'])->name('sales-orders.cancel');
        Route::post('sales-orders/{order}/lines', [SalesOrderController::class, 'addLine'])->name('sales-orders.lines.store');
        Route::post('sales-orders/{order}/schedule-lines', [SalesOrderController::class, 'addSchedule'])->name('sales-orders.schedule-lines.store');
        Route::post('sales-orders/{order}/schedule-lines/{schedule}/actions/cancel', [SalesOrderController::class, 'cancelSchedule'])->name('sales-orders.schedule-lines.cancel');
        Route::post('sales-orders/{order}/schedule-lines/{schedule}/actions/revise', [SalesOrderController::class, 'reviseSchedule'])->name('sales-orders.schedule-lines.revise');
        // D-171: the same schedule lines as a table of part × day
        Route::get('kanban', [KanbanController::class, 'index'])->name('kanban.index');
        // D-122: forecast versions per customer + plant
        Route::post('forecast-versions', [ForecastController::class, 'store'])->name('forecast-versions.store');
        Route::get('forecast-versions/{version}', [ForecastController::class, 'show'])->name('forecast-versions.show');
        Route::put('forecast-versions/{version}/lines', [ForecastController::class, 'putLines'])->name('forecast-versions.lines');
        Route::post('forecast-versions/{version}/actions/activate', [ForecastController::class, 'activate'])->name('forecast-versions.activate');
    });

    // Inventory postings (doc 32 §1.3, ADR-0014): one tenant transaction, retried on deadlock (the posting is idempotent)
    Route::prefix('inventory')->name('inventory.')->middleware(['tenant:retry'])->group(function (): void {
        Route::post('receipts', [ReceiptController::class, 'receive'])->name('receipts.store');
        // D-087, D-121: supplier inbound schedule (reference data)
        Route::post('inbound-lines', [InboundScheduleController::class, 'store'])->name('inbound-lines.store');
        Route::patch('inbound-lines/{line}', [InboundScheduleController::class, 'update'])->name('inbound-lines.update');
        Route::post('inbound-lines/{line}/actions/cancel', [InboundScheduleController::class, 'cancel'])->name('inbound-lines.cancel');
        Route::post('incoming-releases', [ReceiptController::class, 'release'])->name('incoming-releases.store');
        Route::post('transfers', [TransferController::class, 'transfer'])->name('transfers.store');
        Route::post('lot-splits', [LotSplitController::class, 'store'])->name('lot-splits.store');
        Route::post('adjustments', [AdjustmentController::class, 'store'])->name('adjustments.store');
        Route::post('adjustments/{adjustment}/approve', [AdjustmentController::class, 'approve'])->name('adjustments.approve');
        Route::post('adjustments/{adjustment}/reject', [AdjustmentController::class, 'reject'])->name('adjustments.reject');
        // D-143: opening balance at go-live, asked by inventory control, decided by a second person
        Route::post('opening-balances', [OpeningBalanceController::class, 'store'])->name('opening-balances.store');
        Route::get('opening-balances/production-day', [OpeningBalanceController::class, 'day'])->name('opening-balances.day');
        Route::post('opening-balances/{openingBalance}/approve', [OpeningBalanceController::class, 'approve'])->name('opening-balances.approve');
        Route::post('opening-balances/{openingBalance}/reject', [OpeningBalanceController::class, 'reject'])->name('opening-balances.reject');
        Route::post('material-issues', [MaterialFlowController::class, 'issue'])->name('material-issues.store');
        Route::post('material-returns', [MaterialFlowController::class, 'requestReturn'])->name('material-returns.store');
        Route::post('material-returns/{return}/receive', [MaterialFlowController::class, 'receive'])->name('material-returns.receive');
        Route::post('material-returns/{return}/refuse', [MaterialFlowController::class, 'refuse'])->name('material-returns.refuse');
        // A10 PR-4 (doc 45 §3.5): defective raw material back to its supplier or owner customer, decided by a second person
        Route::get('returns-to-sender/origin', [ReturnToSenderController::class, 'origin'])->name('returns-to-sender.origin');
        Route::post('returns-to-sender', [ReturnToSenderController::class, 'store'])->name('returns-to-sender.store');
        Route::post('returns-to-sender/{return}/approve', [ReturnToSenderController::class, 'approve'])->name('returns-to-sender.approve');
        Route::post('returns-to-sender/{return}/reject', [ReturnToSenderController::class, 'reject'])->name('returns-to-sender.reject');
        Route::post('reversals', [ReversalController::class, 'store'])->name('reversals.store');
        Route::post('reversals/{reversal}/approve', [ReversalController::class, 'approve'])->name('reversals.approve');
        Route::post('reversals/{reversal}/reject', [ReversalController::class, 'reject'])->name('reversals.reject');
        Route::post('periods/close-requests', [PeriodController::class, 'requestClose'])->name('periods.close-request');
        Route::post('periods/{period}/close', [PeriodController::class, 'close'])->name('periods.close');
        Route::post('periods/{period}/close-return', [PeriodController::class, 'returnClose'])->name('periods.close-return');
        Route::post('periods/{period}/reopen-requests', [PeriodController::class, 'requestReopen'])->name('periods.reopen-request');
        Route::post('periods/{period}/reopen', [PeriodController::class, 'reopen'])->name('periods.reopen');
        Route::post('periods/{period}/reopen-return', [PeriodController::class, 'returnReopen'])->name('periods.reopen-return');
    });

    // Production → runs and production postings (doc 33 §1.4, D-111): one tenant transaction, retried on deadlock (postings are idempotent)
    Route::prefix('production')->name('production.')->middleware(['tenant:retry'])->group(function (): void {
        // D-171: the released SPK lines of a day as the shop floor works on them
        Route::get('floor', [ProductionFloorController::class, 'index'])->name('floor.index');
        Route::post('runs', [ProductionController::class, 'open'])->name('runs.store');
        Route::get('runs/{run}', [ProductionController::class, 'show'])->name('runs.show');
        Route::post('runs/{run}/actions/close', [ProductionController::class, 'close'])->name('runs.close');
        Route::post('runs/{run}/actions/cancel', [ProductionController::class, 'cancel'])->name('runs.cancel');
        Route::post('postings', [ProductionController::class, 'post'])->name('postings.store');
        // Output without a work order (A15, doc 49, D-162)
        Route::post('unplanned-reports', [UnplannedOutputController::class, 'report'])->name('unplanned.store');
        Route::get('unplanned-reports/options', [UnplannedOutputController::class, 'options'])->name('unplanned.options');
        Route::get('unplanned-reports/{report}', [UnplannedOutputController::class, 'show'])->name('unplanned.show');
        Route::post('unplanned-reports/{report}/actions/review', [UnplannedOutputController::class, 'review'])->name('unplanned.review');
        // Rework Order: repair before the final QC (A17, doc 54, D-165)
        Route::patch('count-differences/{difference}', [CountDifferenceController::class, 'update'])->name('count-differences.update');
        Route::post('rework-orders', [ReworkOrderController::class, 'store'])->name('rework-orders.store');
        Route::get('rework-orders/{order}', [ReworkOrderController::class, 'show'])->name('rework-orders.show');
        Route::post('rework-orders/{order}/postings', [ReworkOrderController::class, 'post'])->name('rework-orders.postings.store');
        Route::post('rework-orders/{order}/actions/cancel', [ReworkOrderController::class, 'cancel'])->name('rework-orders.cancel');
        // SPK per Line — daily dispatch (doc 38, D-138)
        Route::post('spk', [SpkController::class, 'store'])->name('spk.store');
        Route::post('spk/generate', [SpkController::class, 'generate'])->name('spk.generate');
        Route::get('spk/{spk}', [SpkController::class, 'show'])->name('spk.show');
        Route::get('spk/{spk}/options', [SpkController::class, 'options'])->name('spk.options');
        Route::get('spk/{spk}/export', [SpkController::class, 'export'])->name('spk.export');
        Route::get('spk/{spk}/pdf', [SpkController::class, 'pdf'])->name('spk.pdf');
        Route::put('spk/{spk}', [SpkController::class, 'update'])->name('spk.update');
        Route::post('spk/{spk}/actions/release', [SpkController::class, 'release'])->name('spk.release');
        Route::post('spk/{spk}/actions/revise', [SpkController::class, 'revise'])->name('spk.revise');
        Route::post('spk/{spk}/actions/close', [SpkController::class, 'close'])->name('spk.close');
        Route::post('spk/{spk}/actions/cancel', [SpkController::class, 'cancel'])->name('spk.cancel');
        Route::post('spk/{spk}/actions/carry-over', [SpkController::class, 'carryOver'])->name('spk.carry-over');
    });

    // Quality → disposition (doc 33 §1.5, D-113): one tenant transaction, retried on deadlock (postings are idempotent)
    Route::prefix('quality')->name('quality.')->middleware(['tenant:retry'])->group(function (): void {
        Route::post('dispositions', [QualityController::class, 'dispose'])->name('dispositions.store');
        Route::post('release-requests', [QualityController::class, 'requestRelease'])->name('release-requests.store');
        Route::post('release-requests/{release}/approve', [QualityController::class, 'approve'])->name('release-requests.approve');
        Route::post('release-requests/{release}/reject', [QualityController::class, 'reject'])->name('release-requests.reject');
        // A17 PR-3: what a stock line in quality is made of (doc 54 W-4)
        Route::get('stock-lines/{line}/origins', [QualityController::class, 'origins'])->name('stock-lines.origins');
        // A17 PR-2: FG back to repair (doc 54 W-11, D-165)
        Route::post('fg-recalls', [FgRecallController::class, 'store'])->name('fg-recalls.store');
        Route::post('fg-recalls/{recall}/approve', [FgRecallController::class, 'approve'])->name('fg-recalls.approve');
        Route::post('fg-recalls/{recall}/reject', [FgRecallController::class, 'reject'])->name('fg-recalls.reject');
    });

    // Warehouse → FG receipt (doc 33 §1.6, D-114): one tenant transaction, retried on deadlock (postings are idempotent)
    Route::prefix('warehouse')->name('warehouse.')->middleware(['tenant:retry'])->group(function (): void {
        Route::post('fg-receipts', [FgReceiptController::class, 'store'])->name('fg-receipts.store');
    });

    // Delivery → FG allocation and pick (doc 33 §1.7, D-115): one tenant transaction, retried on deadlock (writes are idempotent)
    Route::prefix('delivery')->name('delivery.')->middleware(['tenant:retry'])->group(function (): void {
        Route::get('schedule-lines/{line}', [DeliveryController::class, 'show'])->name('schedule-lines.show');
        Route::get('schedule-lines/{line}/proposal', [DeliveryController::class, 'proposal'])->name('schedule-lines.proposal');
        Route::post('allocations', [DeliveryController::class, 'allocate'])->name('allocations.store');
        Route::post('allocations/{allocation}/release', [DeliveryController::class, 'release'])->name('allocations.release');
        Route::post('picks', [DeliveryController::class, 'pick'])->name('picks.store');
        Route::post('unpicks', [DeliveryController::class, 'unpick'])->name('unpicks.store');
        Route::get('staged', [DeliveryController::class, 'staged'])->name('staged.index');
        Route::post('shipments', [DeliveryController::class, 'ship'])->name('shipments.store');
        // A21 PR-4 (D-171, doc 57 §5): what is due, and allocation, pick and shipment in one act
        Route::get('due', [DirectShipmentController::class, 'due'])->name('due.index');
        Route::post('direct-shipments', [DirectShipmentController::class, 'store'])->name('direct-shipments.store');
        // A10 (doc 45 §3.1–§3.2, D-152): goods back from the customer and what is owed for them
        Route::get('shipments/{shipment}/returnable', [CustomerReturnController::class, 'returnable'])->name('shipments.returnable');
        Route::post('customer-returns', [CustomerReturnController::class, 'store'])->name('customer-returns.store');
        Route::get('customer-returns/{return}', [CustomerReturnController::class, 'show'])->name('customer-returns.show');
        // A10 PR-2 (doc 45 §3.3): the obligation allocated, picked and shipped like a schedule line
        Route::get('replacement-obligations/{obligation}', [DeliveryController::class, 'replacement'])->name('replacement-obligations.show');
        Route::get('replacement-obligations/{obligation}/proposal', [DeliveryController::class, 'replacementProposal'])->name('replacement-obligations.proposal');
        Route::get('staged-replacements', [DeliveryController::class, 'stagedReplacements'])->name('staged-replacements.index');
        Route::patch('replacement-obligations/{obligation}', [CustomerReturnController::class, 'update'])->name('replacement-obligations.update');
        Route::post('replacement-obligations/{obligation}/actions/request-cancel', [CustomerReturnController::class, 'requestCancel'])->name('replacement-obligations.request-cancel');
        Route::post('replacement-obligations/{obligation}/actions/approve-cancel', [CustomerReturnController::class, 'approveCancel'])->name('replacement-obligations.approve-cancel');
        Route::post('replacement-obligations/{obligation}/actions/reject-cancel', [CustomerReturnController::class, 'rejectCancel'])->name('replacement-obligations.reject-cancel');
    });

    // Traceability → lot trace (doc 33 §1.9, D-118): read only
    Route::prefix('traceability')->name('traceability.')->middleware('tenant')->group(function (): void {
        // M5 step 9a (D-145 C-4/C-5): reconcile a work order now; the tenant's tolerance and scale resolution
        Route::post('work-orders/{order}/actions/reconcile', [ReconciliationController::class, 'reconcile'])->name('work-orders.reconcile');
        Route::get('recon-settings', [ReconciliationController::class, 'settings'])->name('recon-settings.show');
        Route::put('recon-settings', [ReconciliationController::class, 'saveSettings'])->name('recon-settings.update');
        // M5 step 9b (D-145 C-1): explain → approve / send back
        Route::get('recon-cases/{case}/adjustments', [ReconCaseController::class, 'adjustments'])->name('recon-cases.adjustments');
        Route::post('recon-cases/{case}/actions/explain', [ReconCaseController::class, 'explain'])->name('recon-cases.explain');
        Route::post('recon-cases/{case}/actions/approve', [ReconCaseController::class, 'approve'])->name('recon-cases.approve');
        Route::post('recon-cases/{case}/actions/reject', [ReconCaseController::class, 'reject'])->name('recon-cases.reject');
        Route::get('lot-trace', [LotTraceController::class, 'show'])->name('lot-trace.show');
    });

    // Query resources (ADR-0008, doc 24 §3): one read-only TenantTransaction; resources registered in config/eora.php
    // A18 (D-166): select all of a list and act on many rows at once
    Route::prefix('bulk')->name('bulk.')->middleware('tenant')->group(function (): void {
        Route::get('{resource}/selection', [BulkController::class, 'selection'])->where('resource', '[a-z][a-z_]*\.[a-z][a-z_]*')->name('selection');
        Route::post('{resource}/actions/{action}', [BulkController::class, 'run'])->where(['resource' => '[a-z][a-z_]*\.[a-z][a-z_]*', 'action' => '[a-z_]+'])->name('run');
    });

    Route::prefix('query')->name('query.')->middleware('tenant')->group(function (): void {
        Route::get('{resource}/schema', [QueryController::class, 'schema'])->where('resource', '[a-z][a-z_]*\.[a-z][a-z_]*')->name('schema');
        Route::get('{resource}', [QueryController::class, 'index'])->where('resource', '[a-z][a-z_]*\.[a-z][a-z_]*')->name('index');
    });

    // Data exchange → Import (doc 29 §1.6, doc 26 §5, ADR-0017, D-081): upload, preview, error file, submit, commit
    Route::prefix('exchange')->name('exchange.')->middleware('tenant')->group(function (): void {
        Route::get('import-templates', [ImportController::class, 'templates'])->name('import-templates.index');
        Route::get('import-templates/{template}/file', [ImportController::class, 'templateFile'])->name('import-templates.file');
        Route::post('imports', [ImportController::class, 'store'])->name('imports.store');
        Route::get('imports/{job}', [ImportController::class, 'show'])->name('imports.show');
        Route::get('imports/{job}/rows', [ImportController::class, 'rows'])->name('imports.rows');
        Route::get('imports/{job}/error-file', [ImportController::class, 'errorFile'])->name('imports.error-file');
        Route::post('imports/{job}/actions/submit', [ImportController::class, 'submit'])->name('imports.submit');
        Route::post('imports/{job}/actions/commit', [ImportController::class, 'commit'])->name('imports.commit');
        Route::post('imports/{job}/actions/reject', [ImportController::class, 'reject'])->name('imports.reject');
        // Data exchange → Export (doc 08, doc 24 §3, D-092): queued job, signed 15-minute link, file kept 24 hours
        Route::post('exports', [ExportController::class, 'store'])->name('exports.store');
        Route::get('exports/{job}', [ExportController::class, 'show'])->name('exports.show');
        Route::post('exports/{job}/link', [ExportController::class, 'link'])->name('exports.link');
        Route::get('exports/{job}/file', [ExportController::class, 'file'])->middleware('signed:relative')->name('exports.file');
    });
});
