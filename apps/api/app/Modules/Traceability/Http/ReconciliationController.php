<?php

declare(strict_types=1);

namespace App\Modules\Traceability\Http;

use App\Modules\Traceability\Queries\WorkOrderResultsQuery;
use App\Modules\Traceability\Variance\WorkOrderReconciler;
use App\Platform\Access\Authorizer;
use App\Platform\Audit\AuditRecorder;
use App\Platform\Http\Concurrency;
use App\Platform\Http\MasterWrites;
use App\Platform\Query\QueryRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Traceability → reconciliation of work orders (M5 step 9a, doc 42 §4, D-144 B-3/B-4, D-145 C-4/C-5).
 *
 * - `POST /traceability/work-orders/{order}/actions/reconcile` (`recon.result.create`, PPC / INV): a new WO result now
 *   (the WO close writes one by itself); PROVISIONAL while the WO is open.
 * - `GET /traceability/recon-settings` (any reader of cases) and `PUT …` (`recon.settings.create`, CSA, If-Match when
 *   the tenant has them): the tenant's default tolerance (GYV pieces AND %, UMV kg AND %; a pair or nothing = strict
 *   default) and the scale resolution behind the UMV measurement floor.
 */
final class ReconciliationController
{
    use MasterWrites {
        update as private updateRow;
    }

    private const string CREATE = 'recon.result.create';

    private const string SETTINGS = 'recon.settings.create';

    public const string NUMBER = '/^\d{1,12}(\.\d{1,6})?$/';

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditRecorder $audit,
        private readonly QueryRunner $rows,
        private readonly WorkOrderReconciler $reconciler,
    ) {}

    /** Reconcile a work order now (201): a new version of its result, held against the tolerance when FINAL. */
    public function reconcile(string $order): JsonResponse
    {
        $db = $this->db();
        $id = $this->existing($db, 'work_orders', $order);
        $plant = (string) $db->selectOne('select plant_id from work_orders where id = ? for update', [$id])->plant_id;
        $this->authorizer->authorize($db, self::CREATE, $this->plantScope($db, $plant));
        $result = $this->reconciler->reconcile($db, $id);
        $this->audit->record($db, 'work_order.reconciled', 'work_order', $id, null, null, ['resultId' => $result], $plant);
        $row = $this->rows->find($db, new WorkOrderResultsQuery, $result) ?? throw new LogicException('Written result not visible.');

        return response()->json(['data' => $row], 201);
    }

    /** The tenant's reconciliation settings; the defaults when none are kept yet (version 0). */
    public function settings(): JsonResponse
    {
        $db = $this->db();
        $this->authorizer->requireAnyOf($db, ['recon.case.view', self::SETTINGS]);
        $row = $db->selectOne('select id, trim_scale(gyv_abs_pcs)::text as ga, trim_scale(gyv_pct)::text as gp, trim_scale(umv_abs_kg)::text as ua,
                                      trim_scale(umv_pct)::text as up, trim_scale(scale_resolution_kg)::text as scale, version from recon_settings');
        $version = $row === null ? 0 : (int) $row->version;

        return Concurrency::withVersion(response()->json(['data' => [
            'gyvAbsPcs' => $row?->ga, 'gyvPct' => $row?->gp, 'umvAbsKg' => $row?->ua, 'umvPct' => $row?->up,
            'scaleResolutionKg' => $row->scale ?? '0.1', 'version' => $version,
        ]]), $version);
    }

    /** Keep the settings (If-Match: the version read; 0 before the first save). Empty pair = strict default. */
    public function saveSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'gyvAbsPcs' => ['nullable', 'integer', 'min:0', 'max:999999999'],
            'gyvPct' => ['nullable', 'string', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            'umvAbsKg' => ['nullable', 'string', 'regex:'.self::NUMBER],
            'umvPct' => ['nullable', 'string', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            'scaleResolutionKg' => ['required', 'string', 'regex:'.self::NUMBER, 'not_regex:/^0+(\.0+)?$/'],
        ]);
        foreach ([['gyvAbsPcs', 'gyvPct'], ['umvAbsKg', 'umvPct']] as [$abs, $pct]) {
            if (isset($data[$abs]) !== isset($data[$pct])) {
                throw ValidationException::withMessages([isset($data[$abs]) ? $pct : $abs => 'A tolerance needs both its amount and its percentage, or neither (strict default).']);
            }
        }
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $this->authorizer->requireAnywhere($db, self::SETTINGS);
        $values = ['gyv_abs_pcs' => $data['gyvAbsPcs'] ?? null, 'gyv_pct' => $data['gyvPct'] ?? null, 'umv_abs_kg' => $data['umvAbsKg'] ?? null,
            'umv_pct' => $data['umvPct'] ?? null, 'scale_resolution_kg' => $data['scaleResolutionKg']];
        $row = $db->selectOne('select id from recon_settings for update');
        if ($row === null) {
            if ($expected !== 0) {
                throw Concurrency::conflict();
            }
            $id = (string) $db->selectOne(
                'insert into recon_settings (tenant_id, gyv_abs_pcs, gyv_pct, umv_abs_kg, umv_pct, scale_resolution_kg)
                 values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?) returning id', array_values($values))->id;
            $this->audit->record($db, 'recon_settings.created', 'recon_settings', $id, null, $this->state($db, 'recon_settings', $id));
        } else {
            $this->updateRow($db, 'recon_settings', 'recon_settings', (string) $row->id, $expected, $values, 'recon_settings.updated');
        }

        return $this->settings();
    }
}
