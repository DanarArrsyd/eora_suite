<?php

declare(strict_types=1);

namespace App\Modules\Core\Http;

use App\Modules\Core\Application\CompanyLogo;
use App\Modules\Core\Queries\CompaniesQuery;
use App\Modules\Core\Queries\LocationsQuery;
use App\Modules\Core\Queries\PlantsQuery;
use App\Modules\Core\Queries\WarehousesQuery;
use App\Platform\Access\Authorizer;
use App\Platform\Access\Scope;
use App\Platform\Audit\AuditRecorder;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Http\Concurrency;
use App\Platform\Http\MasterWrites;
use App\Platform\Query\QueryRunner;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Master Data → organisation (doc 29 §1.1, doc 26 §2.1): companies, plants, warehouses, locations. Runs inside the
 * `tenant` middleware (one TenantTransaction, signed context of the session user). Permission `master.org.create`
 * in a scope covering the record (tenant ⊇ company ⊇ plant). Codes are immutable; edits use If-Match versions;
 * every write is audited with the stored row before and after. Lists are the `core.*` query resources.
 */
final class OrgController
{
    use MasterWrites;

    private const string CREATE = 'master.org.create';

    public const string CODE = 'regex:/^[A-Z0-9][A-Z0-9_-]{0,19}$/';

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditRecorder $audit,
        private readonly QueryRunner $rows,
    ) {}

    /** Create a company of the tenant (tenant scope). */
    public function storeCompany(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', self::CODE],
            'legalName' => ['required', 'string', 'min:1', 'max:200'],
        ]);
        $db = $this->db();
        $this->authorizer->authorize($db, self::CREATE, Scope::tenant());

        $id = $this->insert($db, 'insert into companies (tenant_id, code, legal_name) values ((select c.tenant from ctx_api.context() c), ?, ?) returning id',
            [$data['code'], $data['legalName']], 'A company with this code already exists.');
        $this->audit->record($db, 'company.created', 'company', $id, null, $this->state($db, 'companies', $id), ['code' => $data['code']]);

        return $this->respond($db, new CompaniesQuery, $id, 201);
    }

    /** Rename a company (If-Match). */
    public function updateCompany(Request $request, string $company): JsonResponse
    {
        $data = $request->validate(['legalName' => ['required', 'string', 'min:1', 'max:200']]);
        $version = Concurrency::expectedVersion($request);
        $db = $this->db();
        $this->authorizer->requireAnywhere($db, self::CREATE);
        $id = $this->existing($db, 'companies', $company);
        $this->authorizer->authorize($db, self::CREATE, Scope::company($id));

        $this->update($db, 'companies', 'company', $id, $version, ['legal_name' => $data['legalName']], 'company.updated');

        return $this->respond($db, new CompaniesQuery, $id);
    }

    /**
     * The company's logo for documents (D-150): a PNG or JPEG of at most 2 MB, checked by its content and written again
     * by the server as PNG (margin trimmed, scaled to 900 × 300 px at most, metadata dropped). If-Match on the company.
     */
    public function putCompanyLogo(Request $request, string $company): JsonResponse
    {
        $request->validate(['logo' => ['required', 'file', 'max:2048']]);
        $version = Concurrency::expectedVersion($request);
        $db = $this->db();
        $this->authorizer->requireAnywhere($db, self::CREATE);
        $id = $this->existing($db, 'companies', $company);
        $this->authorizer->authorize($db, self::CREATE, Scope::company($id));
        $file = $request->file('logo');
        $logo = CompanyLogo::fromUpload($file instanceof UploadedFile ? (string) file_get_contents($file->getRealPath()) : '');

        $before = $this->state($db, 'companies', $id);
        // bytea travels as base64 text: a binary string is not valid text for the driver
        if ($db->update("update companies set logo_png = decode(?, 'base64'), logo_updated_at = now() where id = ? and version = ?",
            [base64_encode($logo['png']), $id, $version]) === 0) {
            throw Concurrency::conflict();
        }
        $this->audit->record($db, 'company.logo_updated', 'company', $id, $before, $this->state($db, 'companies', $id),
            ['width' => $logo['width'], 'height' => $logo['height'], 'bytes' => strlen($logo['png'])]);

        return $this->respond($db, new CompaniesQuery, $id);
    }

    /** Removes the company's logo (If-Match): documents print without one. */
    public function deleteCompanyLogo(Request $request, string $company): JsonResponse
    {
        $version = Concurrency::expectedVersion($request);
        $db = $this->db();
        $this->authorizer->requireAnywhere($db, self::CREATE);
        $id = $this->existing($db, 'companies', $company);
        $this->authorizer->authorize($db, self::CREATE, Scope::company($id));
        $before = $this->state($db, 'companies', $id);
        if ($db->update('update companies set logo_png = null, logo_updated_at = null where id = ? and version = ?', [$id, $version]) === 0) {
            throw Concurrency::conflict();
        }
        $this->audit->record($db, 'company.logo_removed', 'company', $id, $before, $this->state($db, 'companies', $id));

        return $this->respond($db, new CompaniesQuery, $id);
    }

    /** The logo as PNG, for whoever reads the organisation (404 when the company has none). */
    public function showCompanyLogo(string $company): Response
    {
        $db = $this->db();
        $scopes = $this->authorizer->requireAnyOf($db, ['master.org.view', self::CREATE]);
        $id = $this->existing($db, 'companies', $company);
        // as for the company list (CompaniesQuery): a company scope covers its company, a plant scope its parent company
        if (! array_filter($scopes, static fn (Scope $s) => $s->covers(Scope::company($id)) || ($s->type === Scope::PLANT && $s->companyId === $id))) {
            throw new NotFoundHttpException;
        }
        $row = $db->selectOne("select encode(logo_png, 'base64') as png from companies where id = ? and logo_png is not null", [$id])
            ?? throw new NotFoundHttpException;

        return response((string) base64_decode((string) $row->png, true), 200, [
            'Content-Type' => 'image/png', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Create a plant in a company (company scope); its virtual locations are created with it. */
    public function storePlant(Request $request): JsonResponse
    {
        $data = $request->validate([
            'companyId' => ['required', 'uuid'],
            'code' => ['required', 'string', self::CODE],
            'name' => ['required', 'string', 'min:1', 'max:200'],
            'timezone' => ['nullable', 'string', Rule::in(DateTimeZone::listIdentifiers())],
        ]);
        $db = $this->db();
        $this->authorizer->requireAnywhere($db, self::CREATE);
        $company = $db->selectOne('select id from companies where id = ?', [strtolower($data['companyId'])])
            ?? throw ValidationException::withMessages(['companyId' => 'Unknown company.']);
        $this->authorizer->authorize($db, self::CREATE, Scope::company((string) $company->id));

        $id = $this->insert($db,
            'insert into plants (tenant_id, company_id, code, name, timezone)
             values ((select c.tenant from ctx_api.context() c), ?, ?, ?, coalesce(?, (select t.timezone from tenants t where t.id = (select c.tenant from ctx_api.context() c))))
             returning id',
            [$company->id, $data['code'], $data['name'], $data['timezone'] ?? null], 'A plant with this code already exists.');
        $this->audit->record($db, 'plant.created', 'plant', $id, null, $this->state($db, 'plants', $id), ['code' => $data['code'], 'companyId' => (string) $company->id], $id);

        return $this->respond($db, new PlantsQuery, $id, 201);
    }

    /** Rename a plant (If-Match). Code, company and time zone are fixed once the plant exists. */
    public function updatePlant(Request $request, string $plant): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'min:1', 'max:200'],
            // D-139: proposed SPK overtime per machine and day above this is flagged; null clears it (no limit)
            'spkOtLimitHours' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'lte:24', 'decimal:0,2'],
            // D-171: finished parts released by QC become FG stock at once, without the FG warehouse's receipt
            'qcOkToFg' => ['sometimes', 'boolean']]);
        $version = Concurrency::expectedVersion($request);
        $db = $this->db();
        $this->authorizer->requireAnywhere($db, self::CREATE);
        $id = $this->existing($db, 'plants', $plant);
        $this->authorizer->authorize($db, self::CREATE, $this->plantScope($db, $id));

        $changes = ['name' => $data['name']];
        if (array_key_exists('spkOtLimitHours', $data)) {
            $changes['spk_ot_limit_hours'] = $data['spkOtLimitHours'] === null ? null : (string) $data['spkOtLimitHours'];
        }
        if (array_key_exists('qcOkToFg', $data)) {
            $changes['qc_ok_to_fg'] = $data['qcOkToFg'] ? 'true' : 'false';
        }
        $this->update($db, 'plants', 'plant', $id, $version, $changes, 'plant.updated', $id);

        return $this->respond($db, new PlantsQuery, $id);
    }

    /** Create a warehouse in a plant (plant scope). */
    public function storeWarehouse(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plantId' => ['required', 'uuid'],
            'code' => ['required', 'string', self::CODE],
            'name' => ['required', 'string', 'min:1', 'max:200'],
            'warehouseType' => ['required', Rule::in(WarehousesQuery::TYPES)],
        ]);
        $db = $this->db();
        $this->authorizer->requireAnywhere($db, self::CREATE);
        $plant = strtolower($data['plantId']);
        if ($db->selectOne('select 1 as ok from plants where id = ?', [$plant]) === null) {
            throw ValidationException::withMessages(['plantId' => 'Unknown plant.']);
        }
        $this->authorizer->authorize($db, self::CREATE, $this->plantScope($db, $plant));

        $id = $this->insert($db,
            'insert into warehouses (tenant_id, plant_id, code, name, warehouse_type) values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?) returning id',
            [$plant, $data['code'], $data['name'], $data['warehouseType']], 'A warehouse with this code already exists in this plant.');
        $this->audit->record($db, 'warehouse.created', 'warehouse', $id, null, $this->state($db, 'warehouses', $id), ['code' => $data['code']], $plant);

        return $this->respond($db, new WarehousesQuery, $id, 201);
    }

    /** Change a warehouse's name, type or status (If-Match). */
    public function updateWarehouse(Request $request, string $warehouse): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:1', 'max:200'],
            'warehouseType' => ['sometimes', Rule::in(WarehousesQuery::TYPES)],
            'status' => ['sometimes', Rule::in(['ACTIVE', 'INACTIVE'])],
        ]);
        $version = Concurrency::expectedVersion($request);
        $db = $this->db();
        $this->authorizer->requireAnywhere($db, self::CREATE);
        $id = $this->existing($db, 'warehouses', $warehouse);
        $plant = (string) $db->selectOne('select plant_id from warehouses where id = ?', [$id])->plant_id;
        $this->authorizer->authorize($db, self::CREATE, $this->plantScope($db, $plant));

        $this->update($db, 'warehouses', 'warehouse', $id, $version, array_filter([
            'name' => $data['name'] ?? null, 'warehouse_type' => $data['warehouseType'] ?? null, 'status' => $data['status'] ?? null,
        ], static fn ($v) => $v !== null), 'warehouse.updated', $plant);

        return $this->respond($db, new WarehousesQuery, $id);
    }

    /** Create a physical location inside an active warehouse (plant scope of the warehouse). */
    public function storeLocation(Request $request): JsonResponse
    {
        $data = $request->validate([
            'warehouseId' => ['required', 'uuid'],
            'code' => ['required', 'string', self::CODE, 'not_regex:/^(V_|MAP-)/'],
            'name' => ['required', 'string', 'min:1', 'max:200'],
            'locationType' => ['required', Rule::in(LocationsQuery::WAREHOUSE_TYPES)],
        ], ['code.not_regex' => 'Codes starting with V_ or MAP- are reserved for virtual and Material at Production locations.']);
        $db = $this->db();
        $this->authorizer->requireAnywhere($db, self::CREATE);
        $warehouse = $db->selectOne('select id, plant_id, status from warehouses where id = ?', [strtolower($data['warehouseId'])])
            ?? throw ValidationException::withMessages(['warehouseId' => 'Unknown warehouse.']);
        $this->authorizer->authorize($db, self::CREATE, $this->plantScope($db, (string) $warehouse->plant_id));
        if ($warehouse->status !== 'ACTIVE') {
            throw ValidationException::withMessages(['warehouseId' => 'This warehouse is inactive.']);
        }

        $id = $this->insert($db,
            'insert into locations (tenant_id, plant_id, warehouse_id, code, name, location_type) values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?) returning id',
            [$warehouse->plant_id, $warehouse->id, $data['code'], $data['name'], $data['locationType']], 'A location with this code already exists in this plant.');
        $this->audit->record($db, 'location.created', 'location', $id, null, $this->state($db, 'locations', $id), ['code' => $data['code'], 'locationType' => $data['locationType']], (string) $warehouse->plant_id);

        return $this->respond($db, new LocationsQuery, $id, 201);
    }

    /** Change a location's name or status (If-Match). Virtual locations are fixed. */
    public function updateLocation(Request $request, string $location): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:1', 'max:200'],
            'status' => ['sometimes', Rule::in(['ACTIVE', 'INACTIVE'])],
        ]);
        $version = Concurrency::expectedVersion($request);
        $db = $this->db();
        $this->authorizer->requireAnywhere($db, self::CREATE);
        $id = $this->existing($db, 'locations', $location);
        $row = $db->selectOne('select plant_id, location_type from locations where id = ?', [$id]);
        $this->authorizer->authorize($db, self::CREATE, $this->plantScope($db, (string) $row->plant_id));
        if (str_starts_with((string) $row->location_type, 'V_')) {
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Virtual location', 'Virtual locations are part of every plant and cannot be changed.');
        }

        $this->update($db, 'locations', 'location', $id, $version, array_filter([
            'name' => $data['name'] ?? null, 'status' => $data['status'] ?? null,
        ], static fn ($v) => $v !== null), 'location.updated', (string) $row->plant_id);

        return $this->respond($db, new LocationsQuery, $id);
    }
}
