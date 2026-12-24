<?php

declare(strict_types=1);

use App\Platform\Http\OpenApi\ProblemResponses;
use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use Illuminate\Support\Facades\Route;

/** @return array<string, mixed> the generated OpenAPI document, same source as `composer openapi:export` */
function openApiDocument(): array
{
    return app(Generator::class)(Scramble::getGeneratorConfig('default'));
}

it('documents readiness as 200 ok and 503 degraded with the real check shape', function () {
    $responses = openApiDocument()['paths']['/health/ready']['get']['responses'];

    expect(array_keys($responses))->toEqualCanonicalizing([200, 503]);

    foreach ([200 => 'ok', 503 => 'degraded'] as $status => $overall) {
        $schema = $responses[$status]['content']['application/json']['schema'];
        $check = $schema['properties']['checks']['properties']['database'];

        expect($schema['properties']['status'])->toBe(['type' => 'string', 'const' => $overall])
            ->and($schema['required'])->toEqualCanonicalizing(['status', 'checks', 'time'])
            ->and($check['properties']['status']['enum'])->toEqualCanonicalizing(['ok', 'fail'])
            ->and(array_keys($check['properties']))->toEqualCanonicalizing(['status', 'latencyMs', 'version', 'error'])
            ->and($check['required'])->toEqualCanonicalizing(['status', 'latencyMs'])
            ->and($schema['properties']['checks']['properties']['redis'])->toBe($check);
    }
});

it('leaves the liveness contract unchanged (200 only)', function () {
    expect(array_keys(openApiDocument()['paths']['/health']['get']['responses']))->toBe([200]);
});

it('documents every v1 error as problem+json with codes from the doc 24 §5 catalogue', function () {
    $catalogue = ['MALFORMED_REQUEST', 'UNAUTHENTICATED', 'SESSION_EXPIRED', 'FORBIDDEN', 'SCOPE_FORBIDDEN', 'SOD_VIOLATION', 'STEP_UP_REQUIRED',
        // two-step sign-in (A4, D-158)
        'MFA_ENROLLMENT_REQUIRED', 'SIGN_IN_AGAIN', 'MFA_CODE_INVALID', 'MFA_LOCKED', 'MFA_REQUIRED', 'MFA_RESET_BY_OPERATOR',
        'NOT_FOUND', 'METHOD_NOT_ALLOWED', 'INVALID_STATE_TRANSITION', 'VERSION_CONFLICT', 'CSRF_TOKEN_MISMATCH', 'VALIDATION_FAILED',
        'RATE_LIMITED', 'RETRYABLE_CONFLICT', 'INTERNAL_ERROR', 'FILTER_NOT_ALLOWED', 'PRECONDITION_REQUIRED',
        // inventory postings (M3)
        'IDEMPOTENCY_KEY_REQUIRED', 'IDEMPOTENCY_KEY_REUSED', 'IDEMPOTENCY_IN_PROGRESS', 'INSUFFICIENT_STOCK', 'INSUFFICIENT_AVAILABLE', 'PERIOD_CLOSED',
        'STOCK_BUSY', 'NO_SUPPLIER_LOCATION', 'NO_ADJUSTMENT_LOCATION', 'NO_OPENING_LOCATION', 'RECON_NOT_FINAL', 'REVERSAL_PENDING', 'REVERSAL_BLOCKED_BY_DOWNSTREAM', 'PERIOD_HAS_PENDING_REQUESTS', 'CORRECTION_REQUIRED', 'INVALID_LEGS', 'INVALID_EFFECTIVE_DATE', 'POSTING_REFUSED',
        // sales orders (M4)
        'REQUIREMENT_DATE_PAST', 'CUSTOMER_PART_INACTIVE', 'SCHEDULE_LINE_ALLOCATED', 'KANBAN_CHANGED',
        // work orders (M4)
        'WO_MASTER_MISSING', 'PRODUCTION_ALREADY_POSTED', 'NO_VIRTUAL_LOCATION', 'NO_FG_LOCATION',
        // delivery (M4)
        'OVER_ALLOCATION',
        // MPS (M5)
        'MPS_INPUTS_CHANGED', 'RECOVERY_INPUTS_CHANGED',
        // processes of a part (D-173)
        'STAGE_ITEM_CODE_TAKEN', 'COUNT_OUTDATED',
        // SPK per Line (D-138)
        'SPK_EXISTS', 'SPK_NUMBER_UNAVAILABLE', 'NOTHING_TO_CARRY'];
    $routes = collect(Route::getRoutes()->getRoutes())->map->getName()->filter(fn ($n) => is_string($n) && str_starts_with($n, 'v1.'))->values();
    $declared = array_keys(ProblemResponses::ERRORS);

    expect($routes->diff($declared)->all())->toBe([]); // a new route must declare its errors
    $document = openApiDocument();
    expect($document['components']['responses'] ?? [])->toBe([]);

    foreach ($document['paths'] as $path => $operations) {
        foreach ($operations as $method => $operation) {
            foreach ($operation['responses'] as $status => $response) {
                if ((int) $status < 400 || $path === '/health/ready') {
                    continue;
                }
                $schema = $response['content']['application/problem+json']['schema'] ?? null;
                expect($schema)->not->toBeNull("{$method} {$path} {$status} is not problem+json")
                    ->and($schema['properties']['status']['enum'])->toBe([(int) $status])
                    ->and(array_diff($schema['properties']['code']['enum'], $catalogue))->toBe([]);
            }
        }
    }
});

it('documents the posting endpoints with the Idempotency-Key header and the posted document (201 posted, 200 replayed)', function () {
    $paths = openApiDocument()['paths'];
    foreach (['/inventory/receipts', '/inventory/incoming-releases', '/inventory/transfers', '/inventory/lot-splits'] as $path) {
        $operation = $paths[$path]['post'];
        $header = collect($operation['parameters'] ?? [])->firstWhere('name', 'Idempotency-Key');
        expect($header)->not->toBeNull($path)
            ->and($header['in'])->toBe('header')
            ->and($header['required'])->toBeTrue();
        foreach ([201, 200] as $status) {
            $data = $operation['responses'][$status]['content']['application/json']['schema']['properties']['data'];
            // a split also answers with the child lots it created
            expect($data['required'])->toBe([...['documentId', 'docNo', 'productionDate', 'replayed', 'lotId', 'lotNo'], ...($path === '/inventory/lot-splits' ? ['children'] : [])]);
        }
    }
});
