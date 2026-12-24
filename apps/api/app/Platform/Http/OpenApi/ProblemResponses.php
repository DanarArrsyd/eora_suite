<?php

declare(strict_types=1);

namespace App\Platform\Http\OpenApi;

use Dedoc\Scramble\Contracts\DocumentTransformer;
use Dedoc\Scramble\Contracts\OperationTransformer;
use Dedoc\Scramble\OpenApiContext;
use Dedoc\Scramble\Support\Generator\Header;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types as T;
use Dedoc\Scramble\Support\RouteInfo;

/**
 * Error contract in the OpenAPI document (doc 24 §5, ADR-0013): every error response of an /api/v1 operation is
 * RFC 9457 `application/problem+json` with the catalogued codes that endpoint can return. Scramble's inferred error
 * responses (Laravel's `{message}` shapes) are replaced. A route without an entry here fails the contract test, so a
 * new endpoint must declare its errors.
 */
final class ProblemResponses implements DocumentTransformer, OperationTransformer
{
    private const array TENANT_READ = [401 => ['UNAUTHENTICATED', 'SESSION_EXPIRED'], 403 => ['FORBIDDEN']];

    private const array TENANT_WRITE = [
        401 => ['UNAUTHENTICATED', 'SESSION_EXPIRED'], 419 => ['CSRF_TOKEN_MISMATCH'], 503 => ['RETRYABLE_CONFLICT'],
    ];

    /** Entering or asking for codes: throttled, and locked after ten wrong ones. */
    private const array CODE = [419 => ['CSRF_TOKEN_MISMATCH'], 429 => ['RATE_LIMITED', 'MFA_LOCKED']];

    private const array SCOPED_403 = [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN', 'SOD_VIOLATION']];

    private const array MASTER_403 = [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN']];

    /** Master-data edit (doc 24 §4): If-Match required (428), stale version (412). */
    private const array MASTER_EDIT = self::TENANT_WRITE + self::MASTER_403 + [
        404 => ['NOT_FOUND'], 412 => ['VERSION_CONFLICT'], 422 => ['VALIDATION_FAILED'], 428 => ['PRECONDITION_REQUIRED'],
    ];

    /** Inventory postings (doc 24 §5, M3): Idempotency-Key required, stock, period and ledger refusals. */
    private const array POSTING = self::TENANT_WRITE + self::MASTER_403 + [
        400 => ['IDEMPOTENCY_KEY_REQUIRED'],
        409 => ['IDEMPOTENCY_KEY_REUSED', 'IDEMPOTENCY_IN_PROGRESS', 'INSUFFICIENT_STOCK', 'INSUFFICIENT_AVAILABLE', 'PERIOD_CLOSED', 'STOCK_BUSY'],
        422 => ['VALIDATION_FAILED', 'INVALID_LEGS', 'INVALID_EFFECTIVE_DATE', 'POSTING_REFUSED'],
    ];

    /**
     * Route name => status => error codes (doc 24 §5 catalogue).
     *
     * @var array<string, array<int, list<string>>>
     */
    public const array ERRORS = [
        'v1.health.live' => [],
        'v1.health.ready' => [], // 503 `degraded` is the documented readiness body, not a problem
        'v1.auth.login' => [401 => ['UNAUTHENTICATED'], 419 => ['CSRF_TOKEN_MISMATCH'], 422 => ['VALIDATION_FAILED'], 429 => ['RATE_LIMITED']],
        // two-step sign-in (A4, D-158)
        'v1.auth.mfa.verify' => self::CODE + [401 => ['UNAUTHENTICATED', 'SESSION_EXPIRED'], 422 => ['VALIDATION_FAILED', 'MFA_CODE_INVALID']],
        'v1.auth.mfa.show' => [401 => ['UNAUTHENTICATED', 'SESSION_EXPIRED'], 429 => ['MFA_LOCKED']],
        'v1.auth.mfa.enrollment.begin' => self::CODE + [401 => ['UNAUTHENTICATED', 'SESSION_EXPIRED'], 403 => ['STEP_UP_REQUIRED', 'SIGN_IN_AGAIN']],
        'v1.auth.mfa.enrollment.confirm' => self::CODE + [401 => ['UNAUTHENTICATED', 'SESSION_EXPIRED'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED', 'MFA_CODE_INVALID']],
        'v1.auth.mfa.recovery-codes' => self::CODE + [401 => ['UNAUTHENTICATED', 'SESSION_EXPIRED'], 403 => ['STEP_UP_REQUIRED'], 409 => ['INVALID_STATE_TRANSITION']],
        'v1.auth.mfa.disable' => self::CODE + [401 => ['UNAUTHENTICATED', 'SESSION_EXPIRED'], 403 => ['STEP_UP_REQUIRED'], 409 => ['MFA_REQUIRED']],
        'v1.core.members.reset-mfa' => self::TENANT_WRITE + [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN', 'SOD_VIOLATION'], 404 => ['NOT_FOUND'],
            409 => ['INVALID_STATE_TRANSITION', 'MFA_RESET_BY_OPERATOR']],
        'v1.auth.logout' => [419 => ['CSRF_TOKEN_MISMATCH']],
        'v1.auth.me' => [401 => ['UNAUTHENTICATED', 'SESSION_EXPIRED']],
        'v1.auth.tenant' => [401 => ['UNAUTHENTICATED', 'SESSION_EXPIRED'], 404 => ['NOT_FOUND'], 419 => ['CSRF_TOKEN_MISMATCH'], 422 => ['VALIDATION_FAILED']],
        'v1.auth.plant' => [401 => ['UNAUTHENTICATED', 'SESSION_EXPIRED'], 404 => ['NOT_FOUND'], 419 => ['CSRF_TOKEN_MISMATCH'], 422 => ['VALIDATION_FAILED']],
        'v1.auth.locale' => [401 => ['UNAUTHENTICATED', 'SESSION_EXPIRED'], 419 => ['CSRF_TOKEN_MISMATCH'], 422 => ['VALIDATION_FAILED']],
        'v1.auth.invitations.accept' => [409 => ['INVALID_STATE_TRANSITION'], 419 => ['CSRF_TOKEN_MISMATCH'], 422 => ['VALIDATION_FAILED'], 429 => ['RATE_LIMITED']],
        'v1.auth.password.forgot' => [419 => ['CSRF_TOKEN_MISMATCH'], 422 => ['VALIDATION_FAILED'], 429 => ['RATE_LIMITED']],
        'v1.auth.password.reset' => [419 => ['CSRF_TOKEN_MISMATCH'], 422 => ['VALIDATION_FAILED'], 429 => ['RATE_LIMITED']],
        // tenant routes answer 403 FORBIDDEN while no tenant is selected
        'v1.inbox.index' => self::TENANT_READ,
        'v1.inbox.read' => self::TENANT_WRITE + [403 => ['FORBIDDEN'], 422 => ['VALIDATION_FAILED']],
        'v1.list-views.index' => self::TENANT_READ + [422 => ['VALIDATION_FAILED']],
        'v1.list-views.store' => self::TENANT_WRITE + [403 => ['FORBIDDEN'], 422 => ['VALIDATION_FAILED']],
        'v1.list-views.destroy' => self::TENANT_WRITE + [403 => ['FORBIDDEN'], 404 => ['NOT_FOUND']],
        // who decides a waiting document (D-129): unknown kinds, ids and documents outside the caller's plant scope are 404
        'v1.approvals.show' => self::TENANT_READ + [404 => ['NOT_FOUND']],
        'v1.core.roles.index' => self::TENANT_READ,
        'v1.core.members.index' => self::TENANT_READ,
        // A19, D-167: single-operator mode, switched by a Supervisor of the whole tenant
        'v1.core.single-operator-mode.show' => self::TENANT_READ,
        // A18, D-166: bulk actions; each row's refusal is in the 200 answer, not a problem
        'v1.bulk.selection' => self::TENANT_READ + [403 => ['FORBIDDEN'], 404 => ['NOT_FOUND'], 422 => ['VALIDATION_FAILED']],
        'v1.bulk.run' => self::TENANT_WRITE + [400 => ['IDEMPOTENCY_KEY_REQUIRED'], 404 => ['NOT_FOUND'], 409 => ['IDEMPOTENCY_KEY_REUSED'], 422 => ['VALIDATION_FAILED']],
        'v1.core.single-operator-mode.update' => self::TENANT_WRITE + [403 => ['FORBIDDEN'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.core.members.invite' => self::TENANT_WRITE + [403 => ['FORBIDDEN'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED'], 429 => ['RATE_LIMITED']],
        'v1.core.members.resend-invitation' => self::TENANT_WRITE + [403 => ['FORBIDDEN'], 404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 429 => ['RATE_LIMITED']],
        'v1.core.members.suspend' => self::TENANT_WRITE + self::SCOPED_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION']],
        'v1.core.members.reactivate' => self::TENANT_WRITE + self::SCOPED_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION']],
        'v1.core.role-assignments.store' => self::TENANT_WRITE + self::SCOPED_403 + [409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.core.role-assignments.revoke' => self::TENANT_WRITE + self::SCOPED_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        // query resources (ADR-0008, doc 24 §3) — M2 step 1
        'v1.query.index' => self::TENANT_READ + [404 => ['NOT_FOUND'], 422 => ['FILTER_NOT_ALLOWED', 'VALIDATION_FAILED']],
        'v1.query.schema' => self::TENANT_READ + [404 => ['NOT_FOUND']],
        // Master Data → organisation (doc 29 §1.1)
        'v1.core.companies.store' => self::TENANT_WRITE + self::MASTER_403 + [422 => ['VALIDATION_FAILED']],
        'v1.core.companies.update' => self::MASTER_EDIT,
        'v1.core.companies.logo.update' => self::MASTER_EDIT,
        'v1.core.companies.logo.destroy' => self::MASTER_EDIT,
        'v1.core.companies.logo.show' => self::TENANT_READ + [404 => ['NOT_FOUND']],
        'v1.core.plants.store' => self::TENANT_WRITE + self::MASTER_403 + [422 => ['VALIDATION_FAILED']],
        'v1.core.plants.update' => self::MASTER_EDIT,
        'v1.core.warehouses.store' => self::TENANT_WRITE + self::MASTER_403 + [422 => ['VALIDATION_FAILED']],
        'v1.core.warehouses.update' => self::MASTER_EDIT,
        // Calendars (D-142, doc 40): versions not started yet may be removed; a version in effect refuses with 409
        'v1.core.calendars.show' => self::TENANT_READ + [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN'], 404 => ['NOT_FOUND']],
        'v1.core.business-calendars.store' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 422 => ['VALIDATION_FAILED']],
        'v1.core.business-calendars.destroy' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION']],
        'v1.core.calendar-exceptions.store' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.core.calendar-exceptions.update' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 412 => ['VERSION_CONFLICT'], 422 => ['VALIDATION_FAILED'], 428 => ['PRECONDITION_REQUIRED']],
        'v1.core.calendar-exceptions.destroy' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.core.shift-calendars.store' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 422 => ['VALIDATION_FAILED']],
        'v1.core.shift-calendars.destroy' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION']],
        'v1.core.locations.store' => self::TENANT_WRITE + self::MASTER_403 + [422 => ['VALIDATION_FAILED']],
        'v1.core.locations.update' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.core.work-centers.store' => self::TENANT_WRITE + self::MASTER_403 + [422 => ['VALIDATION_FAILED']],
        'v1.core.work-centers.update' => self::MASTER_EDIT,
        'v1.core.machines.store' => self::TENANT_WRITE + self::MASTER_403 + [422 => ['VALIDATION_FAILED']],
        'v1.core.machines.update' => self::MASTER_EDIT,
        'v1.core.dies.store' => self::TENANT_WRITE + self::MASTER_403 + [422 => ['VALIDATION_FAILED']],
        'v1.core.dies.update' => self::MASTER_EDIT,
        'v1.core.uoms.store' => self::TENANT_WRITE + self::MASTER_403 + [422 => ['VALIDATION_FAILED']],
        'v1.core.uoms.update' => self::MASTER_EDIT,
        'v1.core.items.store' => self::TENANT_WRITE + self::MASTER_403 + [422 => ['VALIDATION_FAILED']],
        'v1.core.items.update' => self::MASTER_EDIT,
        // creates (201) without If-Match, edits the existing specification at its version
        'v1.core.items.material-spec' => self::MASTER_EDIT,
        'v1.core.uom-conversions.store' => self::TENANT_WRITE + self::MASTER_403 + [422 => ['VALIDATION_FAILED']],
        'v1.core.die-items.store' => self::TENANT_WRITE + self::MASTER_403 + [422 => ['VALIDATION_FAILED']],
        'v1.core.die-items.update' => self::MASTER_EDIT,
        'v1.core.customers.store' => self::TENANT_WRITE + self::MASTER_403 + [422 => ['VALIDATION_FAILED']],
        'v1.core.customers.update' => self::MASTER_EDIT,
        'v1.core.suppliers.store' => self::TENANT_WRITE + self::MASTER_403 + [422 => ['VALIDATION_FAILED']],
        'v1.core.suppliers.update' => self::MASTER_EDIT,
        'v1.core.customer-items.store' => self::TENANT_WRITE + self::MASTER_403 + [422 => ['VALIDATION_FAILED']],
        'v1.core.customer-items.update' => self::MASTER_EDIT,
        // Master Data → routings (doc 29 §1.3)
        'v1.planning.process-types.store' => self::TENANT_WRITE + self::MASTER_403 + [422 => ['VALIDATION_FAILED']],
        'v1.planning.process-types.update' => self::MASTER_EDIT,
        'v1.planning.routings.store' => self::TENANT_WRITE + self::MASTER_403 + [422 => ['VALIDATION_FAILED']],
        'v1.planning.routings.update' => self::MASTER_EDIT,
        'v1.planning.routings.versions.store' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.planning.routing-versions.show' => self::TENANT_READ + self::MASTER_403 + [404 => ['NOT_FOUND']],
        'v1.planning.routing-versions.update' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.routing-versions.operations' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.routing-versions.submit' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.planning.routing-versions.withdraw' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.routing-versions.reject' => self::TENANT_WRITE + self::SCOPED_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.planning.routing-versions.reopen' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION']],
        // maker ≠ checker and the plant scope are decided by lifecycle_api.approve_routing_version
        'v1.planning.routing-versions.approve' => self::TENANT_WRITE + self::SCOPED_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION', 'STAGE_ITEM_CODE_TAKEN'], 422 => ['VALIDATION_FAILED']],
        // BOMs (doc 29 §1.4, D-078) and BOM–routing maps (D-079)
        'v1.planning.bom-versions.store' => self::TENANT_WRITE + self::MASTER_403 + [409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.planning.bom-versions.show' => self::TENANT_READ + [404 => ['NOT_FOUND']],
        'v1.planning.bom-versions.update' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.bom-versions.lines' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.bom-versions.submit' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.planning.bom-versions.withdraw' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.bom-versions.reject' => self::TENANT_WRITE + self::SCOPED_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.planning.bom-versions.reopen' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.bom-versions.approve' => self::TENANT_WRITE + self::SCOPED_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.planning.bom-routing-maps.store' => self::TENANT_WRITE + self::MASTER_403 + [409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.planning.bom-routing-maps.show' => self::TENANT_READ + self::MASTER_403 + [404 => ['NOT_FOUND']],
        'v1.planning.bom-routing-maps.lines' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.bom-routing-maps.submit' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.planning.bom-routing-maps.withdraw' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.bom-routing-maps.reject' => self::TENANT_WRITE + self::SCOPED_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.planning.bom-routing-maps.reopen' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.bom-routing-maps.approve' => self::TENANT_WRITE + self::SCOPED_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        // conversion data (doc 29 §1.5, D-080)
        // D-121: planning parameters per item + plant (no approval) and the supplier inbound schedule (reference data)
        'v1.planning.plan-parameters.store' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 422 => ['VALIDATION_FAILED']],
        'v1.planning.plan-parameters.update' => self::MASTER_EDIT,
        // D-123: MPS per plant; approval by a second person while the inputs are unchanged
        'v1.planning.control-tower.overview' => self::TENANT_READ + self::MASTER_403 + [422 => ['VALIDATION_FAILED']],
        'v1.planning.daily-recovery.index' => self::TENANT_READ + self::MASTER_403 + [422 => ['VALIDATION_FAILED']],
        'v1.planning.daily-recovery.save' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.daily-recovery.create-work-order' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION', 'RECOVERY_INPUTS_CHANGED']],
        'v1.planning.mps-versions.store' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.planning.mps-versions.show' => self::TENANT_READ + [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN'], 404 => ['NOT_FOUND']],
        'v1.planning.mps-versions.recalculate' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.mps-versions.planned-orders.update' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.mps-versions.submit' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.mps-versions.cancel' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.mps-versions.return' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.mps-versions.approve' => self::MASTER_EDIT + self::SCOPED_403 + [409 => ['INVALID_STATE_TRANSITION', 'MPS_INPUTS_CHANGED']],
        // D-124: MRP run (snapshot) from the approved MPS
        'v1.planning.mrp-runs.store' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.planning.mrp-runs.show' => self::TENANT_READ + [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN'], 404 => ['NOT_FOUND']],
        'v1.planning.mrp-runs.release' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.inventory.inbound-lines.store' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 422 => ['VALIDATION_FAILED']],
        'v1.inventory.inbound-lines.update' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.inventory.inbound-lines.cancel' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.item-weights.store' => self::TENANT_WRITE + self::MASTER_403 + [409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.planning.item-weights.show' => self::TENANT_READ + [404 => ['NOT_FOUND']],
        'v1.planning.item-weights.update' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.item-weights.submit' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.planning.item-weights.withdraw' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.item-weights.reject' => self::TENANT_WRITE + self::SCOPED_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.planning.item-weights.reopen' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.item-weights.validate' => self::TENANT_WRITE + self::SCOPED_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.planning.item-weights.retire' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.conversion-profile-versions.store' => self::TENANT_WRITE + self::MASTER_403 + [409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.planning.conversion-profile-versions.show' => self::TENANT_READ + [404 => ['NOT_FOUND']],
        'v1.planning.conversion-profile-versions.update' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.conversion-profile-versions.submit' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.planning.conversion-profile-versions.withdraw' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.conversion-profile-versions.reject' => self::TENANT_WRITE + self::SCOPED_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.planning.conversion-profile-versions.reopen' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.conversion-profile-versions.validate' => self::TENANT_WRITE + self::SCOPED_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.planning.conversion-profile-versions.retire' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.conversion-formulas.index' => self::TENANT_READ,
        'v1.planning.conversion-profiles.update' => self::MASTER_EDIT,
        // import (doc 29 §1.6, ADR-0017, D-081)
        'v1.exchange.import-templates.index' => self::TENANT_READ,
        'v1.exchange.import-templates.file' => self::TENANT_READ + [422 => ['VALIDATION_FAILED']],
        'v1.exchange.imports.store' => self::TENANT_WRITE + self::MASTER_403 + [422 => ['VALIDATION_FAILED']],
        'v1.exchange.imports.show' => self::TENANT_READ + [404 => ['NOT_FOUND']],
        'v1.exchange.imports.rows' => self::TENANT_READ + [404 => ['NOT_FOUND'], 422 => ['VALIDATION_FAILED']],
        'v1.exchange.imports.error-file' => self::TENANT_READ + [404 => ['NOT_FOUND']],
        'v1.exchange.imports.submit' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.exchange.imports.commit' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION']],
        'v1.exchange.imports.reject' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.exchange.exports.store' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 422 => ['VALIDATION_FAILED', 'FILTER_NOT_ALLOWED']],
        'v1.inventory.receipts.store' => [409 => [...self::POSTING[409], 'NO_SUPPLIER_LOCATION']] + self::POSTING,
        'v1.inventory.incoming-releases.store' => self::POSTING,
        'v1.inventory.transfers.store' => self::POSTING,
        'v1.inventory.lot-splits.store' => self::POSTING,
        // D-060, D-100: an adjustment is requested, then approved (posted) or rejected by a second person
        // Work Orders (doc 33 §1.2, D-109): second-person release, If-Match
        'v1.planning.work-orders.store' => self::TENANT_WRITE + self::MASTER_403 + [422 => ['VALIDATION_FAILED']],
        'v1.planning.work-orders.show' => self::TENANT_READ + [404 => ['NOT_FOUND']],
        'v1.planning.work-orders.update' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.work-orders.submit' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.work-orders.withdraw' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.work-orders.return' => self::MASTER_EDIT + self::SCOPED_403 + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.work-orders.release' => self::MASTER_EDIT + self::SCOPED_403 + [409 => ['INVALID_STATE_TRANSITION', 'WO_MASTER_MISSING', 'STAGE_ITEM_CODE_TAKEN']],
        'v1.planning.work-orders.cancel' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        // D-117: close by a planner (nothing left at production, no open run); the exception asked by PPC, decided by CSA/INV
        'v1.planning.work-orders.close' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.planning.work-orders.close-exceptions.store' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'],
            400 => ['IDEMPOTENCY_KEY_REQUIRED'], 409 => ['IDEMPOTENCY_KEY_REUSED', 'IDEMPOTENCY_IN_PROGRESS', 'INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED', 'INVALID_LEGS'],
        ],
        'v1.planning.wo-close-exceptions.approve' => [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN', 'SOD_VIOLATION'], 404 => ['NOT_FOUND'],
            409 => [...self::POSTING[409], 'INVALID_STATE_TRANSITION']] + self::POSTING,
        'v1.planning.wo-close-exceptions.reject' => self::TENANT_WRITE + [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN', 'SOD_VIOLATION'], 404 => ['NOT_FOUND'],
            409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        // Sales Orders (doc 33 §1.1, D-107): drafts and confirmed orders edited with If-Match
        'v1.demand.sales-orders.store' => self::TENANT_WRITE + self::MASTER_403 + [422 => ['VALIDATION_FAILED']],
        'v1.demand.sales-orders.show' => self::TENANT_READ + [404 => ['NOT_FOUND']],
        'v1.demand.sales-orders.update' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.demand.sales-orders.lines' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.demand.sales-orders.confirm' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION', 'REQUIREMENT_DATE_PAST', 'CUSTOMER_PART_INACTIVE']],
        'v1.demand.sales-orders.cancel' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.demand.sales-orders.lines.store' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.demand.sales-orders.schedule-lines.store' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.demand.sales-orders.schedule-lines.cancel' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION', 'SCHEDULE_LINE_ALLOCATED']],
        // D-122: revision of a firm schedule line and forecast versions
        'v1.demand.sales-orders.schedule-lines.revise' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION', 'SCHEDULE_LINE_ALLOCATED']],
        'v1.demand.kanban.index' => self::MASTER_403 + self::TENANT_READ + [422 => ['VALIDATION_FAILED']],
        'v1.demand.kanban.save' => self::TENANT_WRITE + self::MASTER_403 + [409 => ['KANBAN_CHANGED'], 422 => ['VALIDATION_FAILED']],
        'v1.demand.forecast-versions.store' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.demand.forecast-versions.show' => self::TENANT_READ + [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN'], 404 => ['NOT_FOUND']],
        'v1.demand.forecast-versions.lines' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.demand.forecast-versions.activate' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.inventory.adjustments.store' => self::TENANT_WRITE + self::MASTER_403 + [
            400 => ['IDEMPOTENCY_KEY_REQUIRED'], 409 => ['IDEMPOTENCY_KEY_REUSED', 'IDEMPOTENCY_IN_PROGRESS', 'NO_ADJUSTMENT_LOCATION'],
            422 => ['VALIDATION_FAILED', 'INVALID_LEGS'],
        ],
        'v1.inventory.adjustments.approve' => [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN', 'SOD_VIOLATION'], 404 => ['NOT_FOUND'],
            409 => [...self::POSTING[409], 'INVALID_STATE_TRANSITION']] + self::POSTING,
        // D-101: any holder of request_correction asks, a second person with approve decides
        'v1.inventory.reversals.store' => self::TENANT_WRITE + self::MASTER_403 + [
            400 => ['IDEMPOTENCY_KEY_REQUIRED'], 404 => ['NOT_FOUND'],
            409 => ['IDEMPOTENCY_KEY_REUSED', 'IDEMPOTENCY_IN_PROGRESS', 'INVALID_STATE_TRANSITION', 'REVERSAL_PENDING', 'REVERSAL_BLOCKED_BY_DOWNSTREAM'], 422 => ['VALIDATION_FAILED'],
        ],
        'v1.inventory.reversals.approve' => [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN', 'SOD_VIOLATION'], 404 => ['NOT_FOUND'],
            409 => [...self::POSTING[409], 'INVALID_STATE_TRANSITION', 'REVERSAL_BLOCKED_BY_DOWNSTREAM', 'CORRECTION_REQUIRED']] + self::POSTING,
        'v1.inventory.reversals.reject' => self::TENANT_WRITE + [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN', 'SOD_VIOLATION'], 404 => ['NOT_FOUND'],
            409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        // D-102: periods close and reopen on requests decided by a second person
        'v1.inventory.periods.close-request' => self::TENANT_WRITE + self::MASTER_403 + [409 => ['INVALID_STATE_TRANSITION', 'PERIOD_HAS_PENDING_REQUESTS'], 422 => ['VALIDATION_FAILED']],
        'v1.inventory.periods.close' => self::TENANT_WRITE + self::SCOPED_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION', 'PERIOD_HAS_PENDING_REQUESTS']],
        'v1.inventory.periods.close-return' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.inventory.periods.reopen-request' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.inventory.periods.reopen' => self::TENANT_WRITE + self::SCOPED_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION']],
        'v1.inventory.periods.reopen-return' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.inventory.adjustments.reject' => self::TENANT_WRITE + [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN', 'SOD_VIOLATION'], 404 => ['NOT_FOUND'],
            409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        // D-143: opening balance, asked by inventory control, decided by a second person
        'v1.inventory.opening-balances.store' => self::TENANT_WRITE + self::MASTER_403 + [
            400 => ['IDEMPOTENCY_KEY_REQUIRED'], 409 => ['IDEMPOTENCY_KEY_REUSED', 'IDEMPOTENCY_IN_PROGRESS', 'NO_OPENING_LOCATION'],
            422 => ['VALIDATION_FAILED', 'INVALID_LEGS'],
        ],
        'v1.inventory.opening-balances.day' => [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN'], 422 => ['VALIDATION_FAILED']] + self::TENANT_READ,
        'v1.inventory.opening-balances.approve' => [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN', 'SOD_VIOLATION'], 404 => ['NOT_FOUND'],
            409 => [...self::POSTING[409], 'INVALID_STATE_TRANSITION']] + self::POSTING,
        'v1.inventory.opening-balances.reject' => self::TENANT_WRITE + [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN', 'SOD_VIOLATION'], 404 => ['NOT_FOUND'],
            409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        // A10 PR-4 (D-152 R-6): return to sender, asked by the materials PIC, decided by a second person
        'v1.inventory.returns-to-sender.origin' => [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN'], 422 => ['VALIDATION_FAILED']] + self::TENANT_READ,
        'v1.inventory.returns-to-sender.store' => self::TENANT_WRITE + self::MASTER_403 + [
            400 => ['IDEMPOTENCY_KEY_REQUIRED'], 409 => ['IDEMPOTENCY_KEY_REUSED', 'IDEMPOTENCY_IN_PROGRESS', 'NO_SUPPLIER_LOCATION'],
            422 => ['VALIDATION_FAILED', 'INVALID_LEGS'],
        ],
        'v1.inventory.returns-to-sender.approve' => [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN', 'SOD_VIOLATION'], 404 => ['NOT_FOUND'],
            409 => [...self::POSTING[409], 'INVALID_STATE_TRANSITION']] + self::POSTING,
        'v1.inventory.returns-to-sender.reject' => self::TENANT_WRITE + [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN', 'SOD_VIOLATION'], 404 => ['NOT_FOUND'],
            409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        // D-111: production runs (production leader) and production postings (one regular per run, production date and shift)
        'v1.production.floor.index' => self::MASTER_403 + self::TENANT_READ + [422 => ['VALIDATION_FAILED']],
        'v1.production.runs.store' => self::TENANT_WRITE + self::MASTER_403 + [409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.production.runs.show' => self::TENANT_READ + [404 => ['NOT_FOUND']],
        'v1.production.runs.close' => self::MASTER_EDIT + self::SCOPED_403 + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.production.runs.cancel' => self::MASTER_EDIT + self::SCOPED_403 + [409 => ['INVALID_STATE_TRANSITION']],
        // the reason of a count difference, filled in later (D-173)
        'v1.production.count-differences.update' => self::MASTER_EDIT,
        'v1.production.spk.store' => self::TENANT_WRITE + self::MASTER_403 + [409 => ['SPK_EXISTS'], 422 => ['VALIDATION_FAILED']],
        'v1.production.spk.generate' => self::TENANT_WRITE + self::MASTER_403 + [422 => ['VALIDATION_FAILED']],
        'v1.production.spk.show' => self::TENANT_READ + [404 => ['NOT_FOUND']],
        'v1.production.spk.options' => self::TENANT_READ + [404 => ['NOT_FOUND']],
        'v1.production.spk.export' => self::TENANT_READ + [404 => ['NOT_FOUND']],
        'v1.production.spk.pdf' => self::TENANT_READ + [404 => ['NOT_FOUND']],
        'v1.production.spk.update' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.production.spk.release' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION', 'SPK_NUMBER_UNAVAILABLE']],
        'v1.production.spk.revise' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION', 'SPK_EXISTS']],
        'v1.production.spk.close' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.production.spk.carry-over' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION', 'SPK_EXISTS', 'NOTHING_TO_CARRY'], 422 => ['VALIDATION_FAILED']],
        'v1.production.spk.cancel' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.production.postings.store' => [409 => [...self::POSTING[409], 'INVALID_STATE_TRANSITION', 'PRODUCTION_ALREADY_POSTED', 'NO_VIRTUAL_LOCATION']] + self::POSTING,
        // A15 (D-162): output without a work order, and its review by someone other than the reporter
        // A17 (D-165, doc 54): repair before the final QC
        'v1.production.rework-orders.store' => self::TENANT_WRITE + self::MASTER_403 + [400 => ['IDEMPOTENCY_KEY_REQUIRED'],
            409 => ['IDEMPOTENCY_KEY_REUSED', 'IDEMPOTENCY_IN_PROGRESS'], 422 => ['VALIDATION_FAILED']],
        'v1.production.rework-orders.show' => self::TENANT_READ + self::MASTER_403 + [404 => ['NOT_FOUND']],
        'v1.production.rework-orders.postings.store' => [404 => ['NOT_FOUND'], 409 => [...self::POSTING[409], 'INVALID_STATE_TRANSITION']] + self::POSTING,
        'v1.production.rework-orders.cancel' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.production.unplanned.store' => [409 => [...self::POSTING[409], 'INVALID_STATE_TRANSITION', 'PRODUCTION_ALREADY_POSTED', 'NO_VIRTUAL_LOCATION', 'WO_MASTER_MISSING']] + self::POSTING,
        'v1.production.unplanned.options' => self::TENANT_READ + self::MASTER_403 + [409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.production.unplanned.show' => self::TENANT_READ + [404 => ['NOT_FOUND']],
        'v1.production.unplanned.review' => self::SCOPED_403 + self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        // D-113: quality disposition (inspector, never the output reporter) and releases out of policy (second person)
        'v1.quality.dispositions.store' => [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN', 'SOD_VIOLATION'], 409 => [...self::POSTING[409], 'NO_FG_LOCATION']] + self::POSTING,
        'v1.quality.stock-lines.origins' => self::TENANT_READ + self::MASTER_403 + [404 => ['NOT_FOUND']],
        // A17 PR-2 (doc 54 W-11): FG back to repair, asked by an inspector, decided by a second person
        'v1.quality.fg-recalls.store' => self::TENANT_WRITE + self::MASTER_403 + [
            400 => ['IDEMPOTENCY_KEY_REQUIRED'], 409 => ['IDEMPOTENCY_KEY_REUSED', 'IDEMPOTENCY_IN_PROGRESS'], 422 => ['VALIDATION_FAILED', 'INVALID_LEGS'],
        ],
        'v1.quality.fg-recalls.approve' => [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN', 'SOD_VIOLATION'], 404 => ['NOT_FOUND'],
            409 => [...self::POSTING[409], 'INVALID_STATE_TRANSITION']] + self::POSTING,
        'v1.quality.fg-recalls.reject' => self::TENANT_WRITE + [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN', 'SOD_VIOLATION'], 404 => ['NOT_FOUND'],
            409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.quality.release-requests.store' => self::TENANT_WRITE + [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN', 'SOD_VIOLATION'],
            400 => ['IDEMPOTENCY_KEY_REQUIRED'], 409 => ['IDEMPOTENCY_KEY_REUSED', 'IDEMPOTENCY_IN_PROGRESS'], 422 => ['VALIDATION_FAILED', 'INVALID_LEGS'],
        ],
        'v1.quality.release-requests.approve' => [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN', 'SOD_VIOLATION'], 404 => ['NOT_FOUND'],
            409 => [...self::POSTING[409], 'INVALID_STATE_TRANSITION', 'NO_FG_LOCATION']] + self::POSTING,
        'v1.quality.release-requests.reject' => self::TENANT_WRITE + [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN', 'SOD_VIOLATION'], 404 => ['NOT_FOUND'],
            409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        // D-115: FG allocation for a schedule line (delivery), released with the reason; pick and unpick (FG warehouse)
        'v1.delivery.schedule-lines.show' => self::TENANT_READ + [404 => ['NOT_FOUND']],
        'v1.delivery.schedule-lines.proposal' => self::TENANT_READ + [404 => ['NOT_FOUND']],
        'v1.delivery.allocations.store' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 400 => ['IDEMPOTENCY_KEY_REQUIRED'],
            409 => ['IDEMPOTENCY_KEY_REUSED', 'IDEMPOTENCY_IN_PROGRESS', 'INSUFFICIENT_AVAILABLE', 'OVER_ALLOCATION', 'INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.delivery.allocations.release' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.delivery.picks.store' => self::POSTING,
        'v1.delivery.unpicks.store' => self::POSTING,
        // D-116: staged goods of one customer's schedule lines shipped, with the transport (delivery or the FG warehouse)
        'v1.delivery.staged.index' => self::TENANT_READ + [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN'], 422 => ['VALIDATION_FAILED']],
        // Traceability → lot trace (D-118): nothing in the viewer's plants is 404; a shipment traced forward is 422
        'v1.traceability.lot-trace.show' => self::TENANT_READ + [404 => ['NOT_FOUND'], 422 => ['VALIDATION_FAILED']],
        // M5 step 9a (D-145 C-4/C-5): reconcile a work order now; the tenant's reconciliation settings
        'v1.traceability.work-orders.reconcile' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND']],
        'v1.traceability.recon-settings.show' => self::TENANT_READ,
        'v1.traceability.recon-cases.adjustments' => self::TENANT_READ + self::MASTER_403 + [404 => ['NOT_FOUND']],
        'v1.traceability.recon-cases.explain' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.traceability.recon-cases.approve' => self::TENANT_WRITE + self::SCOPED_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION', 'RECON_NOT_FINAL'],
            412 => ['VERSION_CONFLICT'], 428 => ['PRECONDITION_REQUIRED']],
        'v1.traceability.recon-cases.reject' => self::TENANT_WRITE + self::SCOPED_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION'],
            412 => ['VERSION_CONFLICT'], 422 => ['VALIDATION_FAILED'], 428 => ['PRECONDITION_REQUIRED']],
        'v1.traceability.recon-settings.update' => self::TENANT_WRITE + self::MASTER_403 + [412 => ['VERSION_CONFLICT'], 422 => ['VALIDATION_FAILED'], 428 => ['PRECONDITION_REQUIRED']],
        'v1.delivery.due.index' => self::MASTER_403 + self::TENANT_READ + [422 => ['VALIDATION_FAILED']],
        'v1.delivery.direct-shipments.store' => [409 => [...self::POSTING[409], 'NO_VIRTUAL_LOCATION']] + self::POSTING,
        'v1.delivery.shipments.store' => [409 => [...self::POSTING[409], 'NO_VIRTUAL_LOCATION']] + self::POSTING,
        // A10 (doc 45): customer returns and replacement obligations
        'v1.delivery.shipments.returnable' => self::TENANT_READ + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION']],
        'v1.delivery.customer-returns.store' => [404 => ['NOT_FOUND'], 409 => [...self::POSTING[409], 'NO_VIRTUAL_LOCATION', 'INVALID_STATE_TRANSITION']] + self::POSTING,
        'v1.delivery.customer-returns.show' => self::TENANT_READ + self::MASTER_403 + [404 => ['NOT_FOUND']],
        'v1.delivery.replacement-obligations.show' => self::TENANT_READ + self::MASTER_403 + [404 => ['NOT_FOUND']],
        'v1.delivery.replacement-obligations.proposal' => self::TENANT_READ + self::MASTER_403 + [404 => ['NOT_FOUND']],
        'v1.delivery.staged-replacements.index' => self::TENANT_READ + [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN'], 422 => ['VALIDATION_FAILED']],
        'v1.delivery.replacement-obligations.update' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.delivery.replacement-obligations.request-cancel' => self::MASTER_EDIT + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.delivery.replacement-obligations.approve-cancel' => self::MASTER_EDIT + self::SCOPED_403 + [409 => ['INVALID_STATE_TRANSITION']],
        'v1.delivery.replacement-obligations.reject-cancel' => self::MASTER_EDIT + self::SCOPED_403 + [409 => ['INVALID_STATE_TRANSITION']],
        // D-114: FG receipt of QC-released finished goods, posted by the FG warehouse
        'v1.warehouse.fg-receipts.store' => self::POSTING,
        // D-110: issue to a released WO; return asked by production, received (measured) or refused by materials
        'v1.inventory.material-issues.store' => [409 => [...self::POSTING[409], 'INVALID_STATE_TRANSITION']] + self::POSTING,
        'v1.inventory.material-returns.store' => self::TENANT_WRITE + self::MASTER_403 + [
            400 => ['IDEMPOTENCY_KEY_REQUIRED'], 409 => ['IDEMPOTENCY_KEY_REUSED', 'IDEMPOTENCY_IN_PROGRESS'], 422 => ['VALIDATION_FAILED'],
        ],
        'v1.inventory.material-returns.receive' => [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN', 'SOD_VIOLATION'], 404 => ['NOT_FOUND'],
            409 => [...self::POSTING[409], 'INVALID_STATE_TRANSITION', 'COUNT_OUTDATED']] + self::POSTING,
        'v1.inventory.material-returns.refuse' => self::TENANT_WRITE + [403 => ['FORBIDDEN', 'SCOPE_FORBIDDEN', 'SOD_VIOLATION'], 404 => ['NOT_FOUND'],
            409 => ['INVALID_STATE_TRANSITION'], 422 => ['VALIDATION_FAILED']],
        'v1.exchange.exports.show' => self::TENANT_READ + [404 => ['NOT_FOUND']],
        'v1.exchange.exports.link' => self::TENANT_WRITE + self::MASTER_403 + [404 => ['NOT_FOUND'], 409 => ['INVALID_STATE_TRANSITION']],
        'v1.exchange.exports.file' => self::TENANT_READ + [404 => ['NOT_FOUND']],
    ];

    /** Decisions on an approval and changes of access: a code at most 15 minutes old (D-151, D-158; Authorizer::wantsCode). */
    public const array STEP_UP = [
        'v1.core.members.invite', 'v1.core.members.resend-invitation', 'v1.core.members.reset-mfa', 'v1.core.members.suspend', 'v1.core.members.reactivate',
        'v1.core.single-operator-mode.update',
        'v1.bulk.run',
        'v1.core.role-assignments.store', 'v1.core.role-assignments.revoke',
        'v1.planning.mps-versions.approve', 'v1.planning.mps-versions.return', 'v1.planning.work-orders.release', 'v1.planning.work-orders.return',
        'v1.planning.routing-versions.approve', 'v1.planning.routing-versions.reject', 'v1.planning.bom-versions.approve', 'v1.planning.bom-versions.reject',
        'v1.planning.bom-routing-maps.approve', 'v1.planning.bom-routing-maps.reject', 'v1.planning.item-weights.validate', 'v1.planning.item-weights.reject',
        'v1.planning.conversion-profile-versions.validate', 'v1.planning.conversion-profile-versions.reject',
        'v1.planning.wo-close-exceptions.approve', 'v1.planning.wo-close-exceptions.reject',
        'v1.inventory.adjustments.approve', 'v1.inventory.adjustments.reject', 'v1.inventory.opening-balances.approve', 'v1.inventory.opening-balances.reject',
        'v1.inventory.returns-to-sender.approve', 'v1.inventory.returns-to-sender.reject', 'v1.inventory.reversals.approve', 'v1.inventory.reversals.reject',
        'v1.inventory.periods.close', 'v1.inventory.periods.close-return', 'v1.inventory.periods.reopen', 'v1.inventory.periods.reopen-return',
        'v1.quality.fg-recalls.approve', 'v1.quality.fg-recalls.reject',
        'v1.quality.release-requests.approve', 'v1.quality.release-requests.reject', 'v1.traceability.recon-cases.approve', 'v1.traceability.recon-cases.reject',
        'v1.delivery.replacement-obligations.approve-cancel', 'v1.delivery.replacement-obligations.reject-cancel',
    ];

    /** Posting routes (doc 24 §5.3): the Idempotency-Key header and the posted document, 201 first time, 200 on replay. */
    private const array POSTINGS = ['v1.inventory.receipts.store', 'v1.inventory.incoming-releases.store', 'v1.inventory.transfers.store', 'v1.inventory.lot-splits.store',
        'v1.inventory.adjustments.approve', 'v1.inventory.opening-balances.approve', 'v1.inventory.returns-to-sender.approve', 'v1.inventory.reversals.approve', 'v1.inventory.material-issues.store', 'v1.inventory.material-returns.receive', 'v1.production.postings.store', 'v1.production.rework-orders.postings.store',
        'v1.quality.dispositions.store', 'v1.quality.release-requests.approve', 'v1.quality.fg-recalls.approve', 'v1.warehouse.fg-receipts.store',
        'v1.delivery.picks.store', 'v1.delivery.unpicks.store', 'v1.delivery.shipments.store', 'v1.delivery.customer-returns.store',
        'v1.planning.wo-close-exceptions.approve'];

    /** Other writes taking the Idempotency-Key header (ADR-0014), answering with their own body: an allocation (D-115). */
    private const array KEYED = ['v1.delivery.allocations.store', 'v1.delivery.direct-shipments.store', 'v1.production.unplanned.store', 'v1.production.rework-orders.store'];

    /** Requests decided by a second person (D-060): the Idempotency-Key header and the submitted request, 201 first time, 200 on replay. */
    private const array REQUESTS = ['v1.inventory.adjustments.store', 'v1.inventory.opening-balances.store', 'v1.inventory.returns-to-sender.store', 'v1.inventory.reversals.store', 'v1.inventory.material-returns.store', 'v1.quality.release-requests.store', 'v1.quality.fg-recalls.store', 'v1.planning.work-orders.close-exceptions.store'];

    /** Laravel-shaped error components Scramble registers; replaced by the problem responses above. */
    private const array INFERRED_COMPONENTS = ['ValidationException', 'AuthenticationException', 'NotFoundHttpException', 'AuthorizationException', 'AccessDeniedHttpException'];

    public function handle(Operation|OpenApi $subject, RouteInfo|OpenApiContext $context): void
    {
        if ($subject instanceof OpenApi) {
            foreach (self::INFERRED_COMPONENTS as $name) {
                $subject->components->removeResponse($name);
            }

            return;
        }

        assert($context instanceof RouteInfo);
        $errors = self::ERRORS[(string) $context->route->getName()] ?? null;
        if ($errors === null) {
            return; // undeclared route: left as inferred; the contract test fails until it is declared
        }
        if ($errors === []) {
            return;
        }
        if (in_array($context->route->getName(), self::REQUESTS, true)) {
            self::request($subject);
        }
        if (in_array($context->route->getName(), self::POSTINGS, true)) {
            self::posting($subject, $context->route->getName() === 'v1.inventory.lot-splits.store');
        }
        if (in_array($context->route->getName(), self::KEYED, true)) {
            self::idempotencyKey($subject);
        }

        $subject->responses = array_values(array_filter(
            $subject->responses ?? [],
            static fn (Response|Reference $r) => ! ($r instanceof Reference || (int) $r->code >= 400),
        ));
        if (in_array('tenant', array_map(static fn ($m) => is_string($m) ? explode(':', $m)[0] : '', $context->route->gatherMiddleware()), true)) {
            // every tenant endpoint, until a role that requires an authenticator has one (D-158)
            $errors[403] = [...($errors[403] ?? []), 'MFA_ENROLLMENT_REQUIRED'];
            // and every tenant endpoint counts the requests of its user (D-159)
            $errors[429] = array_values(array_unique([...($errors[429] ?? []), 'RATE_LIMITED']));
        }
        if (in_array($context->route->getName(), self::STEP_UP, true)) {
            $errors[403] = [...($errors[403] ?? []), 'STEP_UP_REQUIRED'];
        }
        ksort($errors);
        foreach ($errors as $status => $codes) {
            $response = Response::make($status)
                ->setDescription(implode(', ', $codes))
                ->setContent('application/problem+json', Schema::fromType(self::problemType($codes, $status)));
            if (in_array($status, [429, 503], true)) {
                $response->addHeader('Retry-After', (new Header)->setDescription('Seconds to wait before retrying.')->setSchema(Schema::fromType(new T\IntegerType)));
            }
            $subject->addResponse($response);
        }
    }

    private static function request(Operation $operation): void
    {
        self::idempotencyKey($operation);
        $operation->responses = array_values(array_filter(
            $operation->responses ?? [],
            static fn (Response|Reference $r) => $r instanceof Response && (int) $r->code >= 400,
        ));
        $submitted = (new T\ObjectType)
            ->addProperty('documentId', (new T\StringType)->format('uuid'))
            ->addProperty('status', (new T\StringType)->enum(['SUBMITTED']))
            ->addProperty('replayed', new T\BooleanType)
            ->setRequired(['documentId', 'status', 'replayed']);
        $body = Schema::fromType((new T\ObjectType)->addProperty('data', $submitted)->setRequired(['data']));
        $operation->addResponse(Response::make(201)->setDescription('Submitted; nothing moves until a second person approves it.')->setContent('application/json', $body));
        $operation->addResponse(Response::make(200)->setDescription('Replayed: this key already submitted this request.')->setContent('application/json', $body));
    }

    private static function idempotencyKey(Operation $operation): void
    {
        $operation->addParameters([Parameter::make('Idempotency-Key', 'header')->required(true)
            ->description('One key per posting; a retry with the same key and body answers with what it posted.')
            ->setSchema(Schema::fromType(tap((new T\StringType)->setMin(8)->setMax(200), static function (T\StringType $t): void {
                $t->pattern = '^[A-Za-z0-9._:-]+$';
            })))]);
    }

    private static function posting(Operation $operation, bool $split): void
    {
        self::idempotencyKey($operation);
        $operation->responses = array_values(array_filter(
            $operation->responses ?? [],
            static fn (Response|Reference $r) => $r instanceof Response && (int) $r->code >= 400,
        ));
        $posted = (new T\ObjectType)
            ->addProperty('documentId', (new T\StringType)->format('uuid'))
            ->addProperty('docNo', new T\StringType)
            ->addProperty('productionDate', (new T\StringType)->format('date'))
            ->addProperty('replayed', new T\BooleanType)
            ->addProperty('lotId', (new T\StringType)->format('uuid')->nullable(true))
            ->addProperty('lotNo', (new T\StringType)->nullable(true))
            ->setRequired(['documentId', 'docNo', 'productionDate', 'replayed', 'lotId', 'lotNo']);
        if ($split) {
            // a split answers with its parent lot (lotId, lotNo) and the child lots it created, in number order
            $posted->addProperty('children', (new T\ArrayType)->setItems((new T\ObjectType)
                ->addProperty('lotId', (new T\StringType)->format('uuid'))
                ->addProperty('lotNo', new T\StringType)
                ->addProperty('qty', new T\StringType)
                ->setRequired(['lotId', 'lotNo', 'qty'])));
            $posted->setRequired([...$posted->required, 'children']);
        }
        $body = Schema::fromType((new T\ObjectType)->addProperty('data', $posted)->setRequired(['data']));
        $operation->addResponse(Response::make(201)->setDescription('Posted.')->setContent('application/json', $body));
        $operation->addResponse(Response::make(200)->setDescription('Replayed: this key already posted; nothing new was posted.')->setContent('application/json', $body));
    }

    /** @param  list<string>  $codes */
    private static function problemType(array $codes, int $status): T\ObjectType
    {
        $type = (new T\ObjectType)
            ->addProperty('type', (new T\StringType)->format('uri'))
            ->addProperty('title', new T\StringType)
            ->addProperty('status', (new T\IntegerType)->enum([$status]))
            ->addProperty('code', (new T\StringType)->enum($codes))
            ->addProperty('detail', (new T\StringType)->setDescription('Safe to show; never names permissions, scopes or other tenants.'))
            ->addProperty('message', self::message()->setDescription('The same message by key and values, to show it in the user\'s language; absent when it has no key (English only).'))
            ->addProperty('correlationId', new T\StringType)
            ->addProperty('reference', (new T\StringType)->setDescription('Short support reference derived from the correlation id.'));
        if ($status === 422) {
            $type->addProperty('errors', (new T\ObjectType)->additionalProperties((new T\ArrayType)->setItems(new T\StringType)));
            $type->addProperty('errorMessages', (new T\ObjectType)->additionalProperties((new T\ArrayType)->setItems(self::message()->nullable(true)))
                ->setDescription('Beside each text of `errors`, its key and values; null where it has none.'));
        }

        return $type->setRequired(['type', 'title', 'status', 'code']);
    }

    private static function message(): T\ObjectType
    {
        $type = (new T\ObjectType)->addProperty('key', new T\StringType)
            ->addProperty('params', (new T\ObjectType)->additionalProperties(new T\StringType));

        return $type->setRequired(['key', 'params']);
    }
}
