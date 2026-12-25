<?php

declare(strict_types=1);

namespace App\Modules\Production\Http;

use App\Modules\Planning\Http\WorkOrderController;
use App\Modules\Planning\Routing\StageLeftovers;
use App\Modules\Production\Application\SpkGenerator;
use App\Modules\Production\Application\SpkHours;
use App\Modules\Production\Application\SpkPdf;
use App\Modules\Production\Application\SpkPrintData;
use App\Modules\Production\Application\SpkProgress;
use App\Modules\Production\Application\SpkWorkbook;
use App\Modules\Production\Queries\SpkQuery;
use App\Platform\Access\Authorizer;
use App\Platform\Access\Scope;
use App\Platform\Audit\AuditRecorder;
use App\Platform\Calendar\BusinessCalendar;
use App\Platform\Calendar\ShiftCalendar;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Http\Concurrency;
use App\Platform\Http\MasterWrites;
use App\Platform\Outbox\OutboxPublisher;
use App\Platform\Query\QueryRunner;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * SPK per Line — daily production dispatch (doc 38, D-138), slice 1. The planner drafts one SPK per line (work center) and
 * production date, plans released work-order operations on the line's machines, sees the load per machine against the
 * line's hours per shift, and releases it to production; a released SPK changes only through a revision. An SPK never
 * posts stock. Every write takes If-Match on the SPK and is audited; the database guards repeat each rule.
 */
final class SpkController
{
    use MasterWrites;

    private const string VIEW = 'production.spk.view';

    private const string CREATE = 'production.spk.create';

    private const string RELEASE = 'production.spk.release';

    private const string CLOSE = 'production.spk.close';

    public const string QTY = '/^\d{1,12}(\.\d{1,6})?$/';

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditRecorder $audit,
        private readonly QueryRunner $rows,
        private readonly BusinessCalendar $calendar,
        private readonly OutboxPublisher $outbox,
        private readonly SpkGenerator $generator,
        private readonly WorkOrderController $workOrders,
        private readonly ShiftCalendar $shifts,
    ) {}

    /**
     * Generate SPK (doc 38 §12, D-139) for a plant and a production day (today or later): work orders for the Daily
     * Recovery shortfall + safety stock, released by the planner, and draft SPK lines per line over preferred and
     * alternative machines and shifts, with proposed overtime. Serialised per plant with Daily Recovery; nothing is
     * released to production — the planner reviews each draft SPK.
     */
    public function generate(Request $request): JsonResponse
    {
        $data = $request->validate(['plantId' => ['required', 'uuid'], 'productionDate' => ['required', 'date_format:Y-m-d']]);
        $db = $this->db();
        $plant = $db->selectOne('select id, company_id from plants where id = ?', [strtolower($data['plantId'])])
            ?? throw ValidationException::withMessages(['plantId' => 'Unknown plant.']);
        $scope = Scope::plant((string) $plant->id, (string) $plant->company_id);
        foreach ([self::CREATE, 'planning.wo.create', 'planning.wo.submit'] as $permission) {
            $this->authorizer->authorize($db, $permission, $scope);
        }
        $today = $this->today($db, (string) $plant->id);
        if ($data['productionDate'] < $today) {
            throw ValidationException::withMessages(['productionDate' => "Choose today ({$today}) or a later day."]);
        }
        // a shift calendar in force with no shift that day (e.g. Sunday) means no production: nothing to generate (D-142)
        if ($this->shifts->versionOn($db, (string) $plant->id, $data['productionDate']) !== null
            && $this->shifts->shiftsOn($db, (string) $plant->id, $data['productionDate']) === []) {
            throw ValidationException::withMessages(['productionDate' => 'No shift runs on this day in the calendar in force. Choose a working day.']);
        }
        // one generate or Daily Recovery write at a time per plant: both read and change the same supply
        $db->select('select pg_advisory_xact_lock(hashtextextended(?,0))', ['daily-recovery:'.$plant->id]);
        $result = $this->generator->generate($db, (string) $plant->id, $data['productionDate']);

        return response()->json(['data' => ['plantId' => (string) $plant->id, 'productionDate' => $data['productionDate']] + $result]);
    }

    /** A new DRAFT SPK for a line and a production day (today or later at the plant). */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plantId' => ['required', 'uuid'],
            'workCenterId' => ['required', 'uuid'],
            'productionDate' => ['required', 'date_format:Y-m-d'],
            'reference' => ['nullable', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $db = $this->db();
        $plant = $db->selectOne('select id, company_id from plants where id = ?', [strtolower($data['plantId'])])
            ?? throw ValidationException::withMessages(['plantId' => 'Unknown plant.']);
        $this->authorizer->authorize($db, self::CREATE, Scope::plant((string) $plant->id, (string) $plant->company_id));
        $line = $db->selectOne("select id from work_centers where id = ? and plant_id = ? and status = 'ACTIVE'", [strtolower($data['workCenterId']), $plant->id])
            ?? throw ValidationException::withMessages(['workCenterId' => 'Choose an active line (work center) of this plant.']);
        $today = $this->today($db, (string) $plant->id);
        if ($data['productionDate'] < $today) {
            throw ValidationException::withMessages(['productionDate' => "Choose today ({$today}) or a later day."]);
        }
        if ($db->selectOne("select 1 as ok from spk_headers where plant_id = ? and work_center_id = ? and production_date = ? and status in ('DRAFT', 'RELEASED')",
            [$plant->id, $line->id, $data['productionDate']]) !== null) {
            throw new DomainProblem(409, 'SPK_EXISTS', 'SPK already exists', 'This line already has an SPK for that day. Open it, or revise it if it is released.');
        }
        $id = (string) $db->selectOne(
            'insert into spk_headers (tenant_id, plant_id, work_center_id, production_date, reference, note)
             values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?) returning id',
            [$plant->id, $line->id, $data['productionDate'], self::optionalText($data['reference'] ?? null), self::optionalText($data['note'] ?? null)],
        )->id;
        $this->audit->record($db, 'spk.created', 'spk', $id, null, $this->state($db, 'spk_headers', $id), [], (string) $plant->id);

        return $this->respondSpk($db, $id, 201);
    }

    /** One SPK with its lines, hours per line and load per machine (404 outside the reader's plants). */
    public function show(string $spk): JsonResponse
    {
        $db = $this->db();

        return $this->respondSpk($db, (string) $this->visible($db, $spk)->id);
    }

    /**
     * The SPK as an Excel sheet in the shape of the factory's SPK LINE form (doc 38 §2, slice 4): header, lines with
     * hours and plan vs actual, load per machine, signature boxes. Same reader and scope as the screen; a PDF follows O-010.
     */
    public function export(string $spk): BinaryFileResponse
    {
        $db = $this->db();
        $h = $this->visible($db, $spk);
        $row = $this->detail($db, (string) $h->id);
        $company = $db->selectOne('select c.code, c.legal_name as name from plants p join companies c on c.id = p.company_id where p.id = ?', [$h->plant_id]);
        $me = $db->selectOne('select display_name from users where id = (select c.actor from ctx_api.context() c)');
        $zone = new DateTimeZone($this->calendar->resolve($db, (string) $h->plant_id, new DateTimeImmutable)->timezone);
        // written into the temporary file itself (the download names it .xlsx), so the file deleted after sending is the only one
        $path = tempnam(sys_get_temp_dir(), 'spk-') ?: throw new LogicException('No temporary file for the SPK export.');
        SpkWorkbook::write($path, $row, (string) ($company->name ?? ''), (string) ($me->display_name ?? ''), $zone, SpkPrintData::extras($db, $row['lines']));
        $name = ($row['code'] ?? 'SPK-draft-'.$row['workCenterCode'].'-'.$row['productionDate']).((int) $row['revision'] > 1 ? '-rev'.$row['revision'] : '');

        return response()->download($path, preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $name).'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store',
        ])->deleteFileAfterSend();
    }

    /**
     * The SPK as a printed A4 PDF (doc 38 slice 4, D-150): company logo, SPK LINE form, signature boxes, a watermark while
     * it is not released, and "Printed on … by …" on every page. Same reader and scope as the screen.
     */
    public function pdf(string $spk): Response
    {
        $db = $this->db();
        $h = $this->visible($db, $spk);
        $row = $this->detail($db, (string) $h->id);
        $company = $db->selectOne("select c.legal_name as name, encode(c.logo_png, 'base64') as logo from plants p join companies c on c.id = p.company_id where p.id = ?", [$h->plant_id]);
        $me = $db->selectOne('select display_name from users where id = (select c.actor from ctx_api.context() c)');
        $zone = new DateTimeZone($this->calendar->resolve($db, (string) $h->plant_id, new DateTimeImmutable)->timezone);
        $logo = $company?->logo === null ? null : (base64_decode((string) $company->logo, true) ?: null);
        // every active machine of the line is a column of the form, with or without work that day
        $machines = array_values(array_map(static fn (stdClass $m) => ['id' => (string) $m->id, 'code' => (string) $m->code, 'name' => (string) $m->name],
            $db->select("select id, code, name from machines where work_center_id = ? and status = 'ACTIVE' order by code", [$h->work_center_id])));
        $bytes = SpkPdf::render(SpkPdf::viewData($row, (string) ($company->name ?? ''), $logo, (string) ($me->display_name ?? ''), $zone,
            extras: SpkPrintData::extras($db, $row['lines']), machines: $machines));
        $name = ($row['code'] ?? 'SPK-draft-'.$row['workCenterCode'].'-'.$row['productionDate']).((int) $row['revision'] > 1 ? '-rev'.$row['revision'] : '');

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $name).'.pdf"',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** What the planner can plan on this SPK's line: released WO operations on the line, its machines and the plant's shifts. */
    public function options(string $spk): JsonResponse
    {
        $db = $this->db();
        $h = $this->visible($db, $spk);
        $operations = $db->select(
            "select w.id as work_order_id, w.wo_no, w.status, i.code as item_code, i.name as item_name, pi.code as paired_item_code, trim_scale(w.qty)::text as qty, u.code as uom_code,
                    w.due_date::text as due_date, o.id as operation_id, o.op_seq, pt.name as process_name, o.std_setup_minutes,
                    trim_scale(o.std_good_output_per_hour)::text as sph, trim_scale(o.std_cycle_seconds)::text as cycle_seconds, o.cycle_basis, o.parts_per_cycle,
                    -- with several processes: what the one that reports this operation has to make (D-173)
                    trim_scale(coalesce(st.planned_qty, w.qty))::text as target, case when st.routing_operation_id <> o.id then st.op_seq end as reported_seq, st.process_name as reported_name, st.id as stage_id
               from work_orders w join items i on i.id = w.item_id join uoms u on u.id = w.uom_id
               join routing_operations o on o.routing_version_id = w.routing_version_id and o.work_center_id = ?
               join process_types pt on pt.id = o.process_type_id
               join routing_versions v on v.id = w.routing_version_id left join items pi on pi.id = v.paired_item_id
               left join lateral (select s.id, s.planned_qty, s.routing_operation_id, s.op_seq, sp.name as process_name from work_order_stages s join routing_operations so on so.id = s.routing_operation_id
                                    join process_types sp on sp.id = so.process_type_id where s.work_order_id = w.id and s.op_seq >= o.op_seq order by s.op_seq limit 1) st on true
              where w.plant_id = ? and w.status in ('RELEASED', 'IN_PROGRESS')
              order by w.due_date, w.wo_no, o.op_seq limit 500",
            [$h->work_center_id, $h->plant_id],
        );
        $covered = $this->coveredElsewhere($db, $h);
        $loose = $this->madeWithoutSpk($db, $h);
        // leftovers planned with and gone: nothing to work on, so not proposed (as Generate SPK does)
        $gone = array_column(StageLeftovers::all($db, (string) $h->plant_id)[1], 'qty', 'stage');

        return response()->json(['data' => [
            'operations' => array_map(static fn (stdClass $o) => [
                'workOrderId' => (string) $o->work_order_id, 'workOrderCode' => (string) $o->wo_no, 'workOrderStatus' => (string) $o->status,
                'itemCode' => (string) $o->item_code, 'itemName' => (string) $o->item_name,
                'pairedItemCode' => $o->paired_item_code === null ? null : (string) $o->paired_item_code, 'qty' => (string) $o->qty, 'uomCode' => (string) $o->uom_code,
                'dueDate' => (string) $o->due_date, 'operationId' => (string) $o->operation_id, 'opSeq' => (int) $o->op_seq, 'processName' => (string) $o->process_name,
                'setupMinutes' => SpkHours::plain((string) $o->std_setup_minutes), 'sph' => SpkHours::sph($o),
                // what the process has to make, and what of it is neither planned on another SPK nor made
                'plannedQty' => (string) $o->target,
                'openQty' => SpkHours::plain(self::rest((string) $o->target, $covered[$o->work_order_id.'|'.$o->operation_id] ?? '0', $loose[$o->stage_id ?? $o->work_order_id] ?? '0', $gone[$o->stage_id ?? ''] ?? '0')),
                'reportedBy' => $o->reported_seq === null ? null : ['opSeq' => (int) $o->reported_seq, 'processName' => (string) $o->reported_name],
            ], $operations),
            'machines' => array_map(static fn (stdClass $m) => ['id' => (string) $m->id, 'code' => (string) $m->code, 'name' => (string) $m->name],
                $db->select("select id, code, name from machines where work_center_id = ? and status = 'ACTIVE' order by code", [$h->work_center_id])),
            // the shifts that run on the SPK's day (D-142: weekday times), in the order they run
            'shifts' => array_map(static fn (array $s) => ['id' => $s['id'], 'code' => $s['code'], 'name' => $s['name']],
                $this->shifts->shiftsOn($db, (string) $h->plant_id, (string) $h->production_date)),
        ]]);
    }

    /** @return numeric-string what is left of a target, never below zero */
    private static function rest(string $target, string ...$taken): string
    {
        $left = array_reduce($taken, static fn (string $t, string $q): string => bcsub(SpkHours::num($t), SpkHours::num($q), 6), $target);

        return bccomp(SpkHours::num($left), '0', 6) > 0 ? SpkHours::num($left) : '0';
    }

    /**
     * Good and NG pieces of runs that were opened without an SPK line, by process, or by work order when it has none; of a
     * pair the part with more pieces.
     *
     * @return array<string, string>
     */
    private function madeWithoutSpk(EoraPostgresConnection $db, stdClass $h): array
    {
        return array_column($db->select(
            "select x.k, max(x.qty)::text as qty from (
                select coalesce(r.stage_id, w.id)::text as k, m.item_id, sum(m.qty_signed) as qty
                  from production_runs r join work_orders w on w.id = r.work_order_id and w.status in ('RELEASED', 'IN_PROGRESS')
                  join inventory_documents d on d.source_id = r.id and d.doc_type = 'PRODUCTION_POSTING' and d.status = 'POSTED'
                  join inventory_movements m on m.document_id = d.id and m.qty_signed > 0 and m.movement_code in ('OUTPUT_GOOD', 'OUTPUT_NG_REWORK', 'OUTPUT_NG_REJECT')
                 where w.plant_id = ? and r.spk_line_id is null group by 1, 2) x group by x.k",
            [$h->plant_id],
        ), 'qty', 'k');
    }

    /**
     * What other SPKs plan of each work order operation of this line; a closed one counts for what it made. This SPK and the
     * one it revises are left out: their lines are on the screen that asks.
     *
     * @return array<string, string> by "work order|operation"
     */
    private function coveredElsewhere(EoraPostgresConnection $db, stdClass $h): array
    {
        $lines = $db->select(
            "select l.work_order_id, l.routing_operation_id, l.line_key, l.planned_qty::text as planned, x.status
               from spk_lines l join spk_headers x on x.id = l.spk_id join work_orders w on w.id = l.work_order_id and w.status in ('RELEASED', 'IN_PROGRESS')
              where x.work_center_id = ? and x.id <> ? and x.id is distinct from ?::uuid and x.status in ('DRAFT', 'RELEASED', 'CLOSED')
                and not exists (select 1 from spk_headers r where r.previous_id = x.id and r.status = 'DRAFT')",
            [$h->work_center_id, $h->id, $h->previous_id],
        );
        $progress = SpkProgress::of($db, array_values(array_unique(array_map(static fn (stdClass $l): string => (string) $l->line_key, $lines))));
        $out = [];
        foreach ($lines as $l) {
            $done = SpkHours::num($progress[(string) $l->line_key]->done());
            $planned = SpkHours::num((string) $l->planned);
            $key = $l->work_order_id.'|'.$l->routing_operation_id;
            $out[$key] = bcadd(SpkHours::num($out[$key] ?? '0'), $l->status === 'CLOSED' || bccomp($done, $planned, 6) > 0 ? $done : $planned, 6);
        }

        return $out;
    }

    /** Replaces the header text and all lines of a DRAFT SPK (If-Match). */
    public function update(Request $request, string $spk): JsonResponse
    {
        $data = $request->validate([
            'reference' => ['nullable', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:500'],
            'lines' => ['present', 'array', 'max:200'],
            'lines.*.workOrderId' => ['required', 'uuid'],
            'lines.*.routingOperationId' => ['required', 'uuid'],
            'lines.*.machineId' => ['required', 'uuid'],
            'lines.*.shiftId' => ['nullable', 'uuid'],
            'lines.*.plannedQty' => ['required', 'string', 'regex:'.SpkController::QTY],
            'lines.*.priority' => ['required', 'integer', 'min:1', 'max:99'],
            'lines.*.setupMinutes' => ['nullable', 'numeric', 'min:0', 'max:1440'],
            'lines.*.qcSampleMinutes' => ['nullable', 'numeric', 'min:0', 'max:1440'],
            'lines.*.note' => ['nullable', 'string', 'max:300'],
            // the line it continues (slice 3): a line of this draft or of the SPK it revises; omitted for a new line
            'lines.*.lineKey' => ['nullable', 'uuid', 'distinct'],
        ]);
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $h = $this->writable($db, $spk, ['DRAFT'], self::CREATE);
        $known = $this->knownKeys($db, $h);
        $given = [];
        foreach ($data['lines'] as $line) {
            if (isset($line['lineKey'])) {
                $given[] = strtolower((string) $line['lineKey']);
            }
        }
        $progress = SpkProgress::of($db, $given);
        $checked = [];
        foreach ($data['lines'] as $i => $line) {
            $key = isset($line['lineKey']) ? strtolower((string) $line['lineKey']) : null;
            if ($key !== null && ! array_key_exists($key, $known)) {
                throw ValidationException::withMessages(["lines.{$i}.lineKey" => 'This line is not on this SPK or on the SPK it revises. Add it as a new line.']);
            }
            $row = $this->checkedLine($db, $h, $line, $i);
            if ($key !== null) {
                $this->keepsProgress($progress[$key], $row, $i);
            }
            $checked[] = $row + ['line_key' => $key, 'carried_from_key' => $key === null ? null : $known[$key]];
        }
        $generated = $this->generatedOn($db, (string) $h->id);
        $before = $this->state($db, 'spk_headers', (string) $h->id);
        if ($db->update('update spk_headers set reference = ?, note = ? where id = ? and version = ?',
            [self::optionalText($data['reference'] ?? null), self::optionalText($data['note'] ?? null), $h->id, $expected]) === 0) {
            throw Concurrency::conflict();
        }
        $db->delete('delete from spk_lines where spk_id = ?', [$h->id]);
        foreach ($checked as $n => $line) {
            $db->insert(
                'insert into spk_lines (tenant_id, spk_id, line_no, work_order_id, routing_operation_id, machine_id, shift_id, planned_qty, priority, setup_minutes, qc_sample_minutes, note, line_key, carried_from_key)
                 values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, coalesce(?::uuid, uuidv7()), ?)',
                [$h->id, $n + 1, ...array_values($line)],
            );
        }
        $this->audit->record($db, 'spk.updated', 'spk', (string) $h->id, $before, $this->state($db, 'spk_headers', (string) $h->id), ['lines' => count($checked)], (string) $h->plant_id);
        $this->cancelUnplanned($db, $generated, (string) $h->plant_id);

        return $this->respondSpk($db, (string) $h->id);
    }

    /**
     * DRAFT → RELEASED (If-Match). The number `SPK-<company>-<DDMMYY of release>-<0001>` (S-5) is taken now from a daily
     * series per company; a revision keeps its SPK's number and supersedes it. Production of the plant is told.
     */
    public function release(Request $request, string $spk): JsonResponse
    {
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $h = $this->writable($db, $spk, ['DRAFT'], self::RELEASE);
        if ($db->selectOne('select 1 as ok from spk_lines where spk_id = ? limit 1', [$h->id]) === null) {
            throw ValidationException::withMessages(['lines' => 'Add at least one line before releasing the SPK.']);
        }
        // the planned WOs must still be released or in production; FOR SHARE holds off a concurrent cancel until this commits
        $planned = $db->select(
            'select w.wo_no, w.status from work_orders w where w.id in (select l.work_order_id from spk_lines l where l.spk_id = ?) order by w.id for share of w',
            [$h->id],
        );
        $blocked = array_values(array_map(static fn (stdClass $w) => (string) $w->wo_no,
            array_filter($planned, static fn (stdClass $w) => ! in_array($w->status, ['RELEASED', 'IN_PROGRESS'], true))));
        if ($blocked !== []) {
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Work order no longer released',
                implode(', ', $blocked).' is no longer released or in production. Remove its lines and save before releasing.');
        }
        // the planned machines must still be active on this line; FOR SHARE holds off a concurrent machine change until this commits
        $machines = $db->select(
            'select m.code, m.status, m.work_center_id from machines m where m.id in (select l.machine_id from spk_lines l where l.spk_id = ?) order by m.id for share of m',
            [$h->id],
        );
        $idle = array_values(array_map(static fn (stdClass $m) => (string) $m->code,
            array_filter($machines, static fn (stdClass $m) => $m->status !== 'ACTIVE' || $m->work_center_id !== $h->work_center_id)));
        if ($idle !== []) {
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Machine no longer on this line',
                implode(', ', $idle).' is no longer an active machine of this line. Move its lines to another machine and save before releasing.');
        }
        // shifts saved before a new calendar version came into force for the day are no longer shifts of that day
        $stale = $db->select(
            'select l.line_no from spk_lines l where l.spk_id = ? and l.shift_id is not null
                and not exists (select 1 from shifts s where s.id = l.shift_id and s.shift_calendar_id is not distinct from ?::uuid) order by l.line_no',
            [$h->id, $this->shiftCalendar($db, (string) $h->plant_id, (string) $h->production_date)],
        );
        if ($stale !== []) {
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Shift calendar changed',
                'Line '.implode(', ', array_map(static fn (stdClass $l) => (string) $l->line_no, $stale)).' uses a shift that is no longer in the calendar for this day. Pick the shift again and save before releasing.');
        }
        $this->checkProgress($db, $h);
        $number = $h->previous_id !== null
            ? (string) $db->selectOne('select spk_no from spk_headers where id = ?', [$h->previous_id])->spk_no
            : $this->nextNumber($db, $h);
        $before = $this->state($db, 'spk_headers', (string) $h->id);
        // generated WOs the revision dropped are reconciled once the released plan they were on is superseded (D-139)
        $generated = $h->previous_id === null ? [] : $this->generatedOn($db, (string) $h->previous_id);
        if ($h->previous_id !== null) {
            $previous = $this->state($db, 'spk_headers', (string) $h->previous_id);
            if ($db->update("update spk_headers set status = 'SUPERSEDED' where id = ? and status = 'RELEASED'", [$h->previous_id]) !== 1) {
                throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'SPK changed', 'The SPK this revision replaces is no longer released. Reload it.');
            }
            $this->audit->record($db, 'spk.superseded', 'spk', (string) $h->previous_id, $previous, $this->state($db, 'spk_headers', (string) $h->previous_id), [], (string) $h->plant_id);
        }
        if ($db->update("update spk_headers set status = 'RELEASED', spk_no = ?, released_by = (select c.actor from ctx_api.context() c), released_at = now()
                          where id = ? and version = ?", [$number, $h->id, $expected]) === 0) {
            throw Concurrency::conflict();
        }
        $this->audit->record($db, 'spk.released', 'spk', (string) $h->id, $before, $this->state($db, 'spk_headers', (string) $h->id), ['spkNo' => $number], (string) $h->plant_id);
        $this->cancelUnplanned($db, $generated, (string) $h->plant_id);
        // production is told through the outbox (SpkReleasedNotifier), in this transaction
        $this->outbox->publish($db, 'production.spk_released', 'spk', (string) $h->id, ['plantId' => (string) $h->plant_id, 'spkNo' => $number, 'revision' => (int) $h->revision]);

        return $this->respondSpk($db, (string) $h->id);
    }

    /** RELEASED → a new DRAFT revision with the same lines and a reason; the released SPK stays in force until it is released. */
    public function revise(Request $request, string $spk): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $h = $this->writable($db, $spk, ['RELEASED'], self::CREATE);
        if ((int) $h->version !== $expected) {
            throw Concurrency::conflict();
        }
        if ($db->selectOne("select 1 as ok from spk_headers where previous_id = ? and status = 'DRAFT'", [$h->id]) !== null) {
            throw new DomainProblem(409, 'SPK_EXISTS', 'Revision already drafted', 'This SPK already has a draft revision. Open it.');
        }
        $id = (string) $db->selectOne(
            'insert into spk_headers (tenant_id, plant_id, work_center_id, production_date, revision, previous_id, reference, note, revision_reason)
             values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?, ?, ?, ?) returning id',
            [$h->plant_id, $h->work_center_id, $h->production_date, (int) $h->revision + 1, $h->id, $h->reference, $h->note, trim($data['reason'])],
        )->id;
        $db->insert(
            'insert into spk_lines (tenant_id, spk_id, line_no, work_order_id, routing_operation_id, machine_id, shift_id, planned_qty, priority, setup_minutes, qc_sample_minutes, note, line_key, carried_from_key)
             select tenant_id, ?, line_no, work_order_id, routing_operation_id, machine_id,
                    -- a shift of a calendar no longer in force on the day is cleared: the planner picks the new one on the draft
                    case when exists (select 1 from shifts s where s.id = l.shift_id and s.shift_calendar_id = ?) then shift_id end,
                    planned_qty, priority, setup_minutes, qc_sample_minutes, note, line_key, carried_from_key
               from spk_lines l where l.spk_id = ? and exists (select 1 from work_orders w where w.id = l.work_order_id and w.status in (\'RELEASED\', \'IN_PROGRESS\'))
                and exists (select 1 from machines m where m.id = l.machine_id and m.status = \'ACTIVE\' and m.work_center_id = ?)',
            [$id, $this->shiftCalendar($db, (string) $h->plant_id, (string) $h->production_date), $h->id, $h->work_center_id],
        );
        $this->audit->record($db, 'spk.revised', 'spk', $id, null, $this->state($db, 'spk_headers', $id), ['revises' => (string) $h->id, 'reason' => trim($data['reason'])], (string) $h->plant_id);

        return $this->respondSpk($db, $id, 201);
    }

    /** RELEASED → CLOSED (If-Match): the day's plan is done. */
    public function close(Request $request, string $spk): JsonResponse
    {
        return $this->move($request, $spk, 'RELEASED', 'CLOSED', self::CLOSE, 'spk.closed', ', closed_by = (select c.actor from ctx_api.context() c), closed_at = now()');
    }

    /** DRAFT → CANCELLED (If-Match); a cancelled revision leaves its released SPK in force. */
    public function cancel(Request $request, string $spk): JsonResponse
    {
        return $this->move($request, $spk, 'DRAFT', 'CANCELLED', self::CREATE, 'spk.cancelled', '');
    }

    /**
     * Carry over (doc 38 §3 step 6, slice 3): the remaining quantity of each line of a CLOSED SPK — planned − (good + NG)
     * posted on it — onto the same line's draft SPK of a later day (created when the day has none). The planner reviews
     * and releases it; nothing is moved automatically. A line is carried once; a line whose work order no longer runs, or
     * whose machine left the line, is listed instead. Refused while a run started from a carried line is still open.
     */
    public function carryOver(Request $request, string $spk): JsonResponse
    {
        $data = $request->validate(['productionDate' => ['required', 'date_format:Y-m-d']]);
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $source = $this->writable($db, $spk, ['CLOSED'], self::CREATE);
        if ((int) $source->version !== $expected) {
            throw Concurrency::conflict();
        }
        $today = $this->today($db, (string) $source->plant_id);
        $earliest = max($today, (new DateTimeImmutable((string) $source->production_date))->modify('+1 day')->format('Y-m-d'));
        if ($data['productionDate'] < $earliest) {
            throw ValidationException::withMessages(['productionDate' => "Choose {$earliest} or a later day."]);
        }
        $lines = $db->select(
            "select l.line_key, l.line_no, l.work_order_id, w.wo_no, w.status as wo_status, wu.code as uom_code, l.routing_operation_id, l.machine_id, m.code as machine_code,
                    (m.status = 'ACTIVE' and m.work_center_id = ?) as machine_ok, l.shift_id, trim_scale(l.planned_qty)::text as planned_qty,
                    l.priority, l.setup_minutes, l.qc_sample_minutes, l.note,
                    exists (select 1 from spk_lines c join spk_headers ch on ch.id = c.spk_id where c.carried_from_key = l.line_key and ch.status <> 'CANCELLED') as carried
               from spk_lines l join work_orders w on w.id = l.work_order_id join uoms wu on wu.id = w.uom_id join machines m on m.id = l.machine_id
              where l.spk_id = ? order by l.priority, l.line_no",
            [$source->work_center_id, $source->id],
        );
        $progress = SpkProgress::of($db, SpkProgress::keys($lines));
        $open = array_values(array_filter(array_map(static fn (SpkProgress $p) => $p->openRunCode, $progress)));
        if ($open !== []) {
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Run still open',
                implode(', ', $open).' is still open on this SPK. Close or cancel it before carrying the rest over.');
        }
        $dayShifts = array_column($this->shifts->shiftsOn($db, (string) $source->plant_id, $data['productionDate']), 'id');
        $carry = [];
        $skipped = [];
        foreach ($lines as $l) {
            $left = $progress[(string) $l->line_key]->remaining((string) $l->planned_qty);
            $why = match (true) {
                $left === '0' => null,
                (bool) $l->carried => 'already carried over',
                ! in_array($l->wo_status, ['RELEASED', 'IN_PROGRESS'], true) => 'work order is '.strtolower(str_replace('_', ' ', (string) $l->wo_status)),
                ! $l->machine_ok => "machine {$l->machine_code} is no longer on this line",
                default => '',
            };
            if ($why === '') {
                $carry[] = [$l, $left];
            } elseif ($why !== null) {
                $skipped[] = ['lineNo' => (int) $l->line_no, 'workOrderCode' => (string) $l->wo_no, 'remainingQty' => $left, 'uomCode' => (string) $l->uom_code, 'reason' => $why];
            }
        }
        if ($carry === []) {
            throw new DomainProblem(409, 'NOTHING_TO_CARRY', 'Nothing to carry over', $skipped === []
                ? 'Every line of this SPK is done: nothing is left to make.'
                : 'No line can be carried over: '.implode('; ', array_map(static fn (array $s) => "line {$s['lineNo']} ({$s['workOrderCode']}) {$s['reason']}", $skipped)).'.');
        }
        $target = $db->selectOne("select id, status from spk_headers where plant_id = ? and work_center_id = ? and production_date = ? and status in ('DRAFT', 'RELEASED')
                                   order by status = 'DRAFT' desc limit 1 for update", [$source->plant_id, $source->work_center_id, $data['productionDate']]);
        if ($target !== null && $target->status === 'RELEASED') {
            throw new DomainProblem(409, 'SPK_EXISTS', 'SPK already released for that day', 'This line already has a released SPK for that day. Revise it, then carry over into the revision.');
        }
        if ($target === null) {
            $id = (string) $db->selectOne(
                'insert into spk_headers (tenant_id, plant_id, work_center_id, production_date, note)
                 values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?) returning id',
                [$source->plant_id, $source->work_center_id, $data['productionDate'], 'Carry-over from '.$source->spk_no],
            )->id;
            $this->audit->record($db, 'spk.created', 'spk', $id, null, $this->state($db, 'spk_headers', $id), [], (string) $source->plant_id);
        } else {
            $id = (string) $target->id;
            // a planner's open editor on that draft gets a conflict instead of saving over the carried lines
            $db->update('update spk_headers set note = note where id = ?', [$id]);
        }
        $before = $this->state($db, 'spk_headers', $id);
        $next = (int) $db->selectOne('select coalesce(max(line_no), 0) as n from spk_lines where spk_id = ?', [$id])->n;
        if ($next + count($carry) > 999) {
            throw ValidationException::withMessages(['productionDate' => 'The SPK of that day has no room for more lines.']);
        }
        foreach ($carry as $n => [$l, $left]) {
            $db->insert(
                'insert into spk_lines (tenant_id, spk_id, line_no, work_order_id, routing_operation_id, machine_id, shift_id, planned_qty, priority, setup_minutes, qc_sample_minutes, note, carried_from_key)
                 values ((select c.tenant from ctx_api.context() c), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $next + $n + 1, $l->work_order_id, $l->routing_operation_id, $l->machine_id,
                    // a shift of the source day stays only when it also runs that day
                    in_array($l->shift_id, $dayShifts, true) ? $l->shift_id : null,
                    $left, $l->priority, $l->setup_minutes, $l->qc_sample_minutes, $l->note, $l->line_key],
            );
        }
        $this->audit->record($db, 'spk.carried_over', 'spk', $id, $before, $this->state($db, 'spk_headers', $id),
            ['from' => (string) $source->id, 'spkNo' => $source->spk_no, 'lines' => count($carry), 'skipped' => count($skipped)], (string) $source->plant_id);

        $response = $this->respondSpk($db, $id, $target === null ? 201 : 200);
        $body = $response->getData(true);
        $body['meta'] = ['carriedFrom' => (string) $source->spk_no, 'carried' => count($carry), 'skipped' => $skipped];

        return $response->setData($body);
    }

    private function move(Request $request, string $spk, string $from, string $to, string $permission, string $action, string $extra): JsonResponse
    {
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $h = $this->writable($db, $spk, [$from], $permission);
        $generated = $to === 'CANCELLED' ? $this->generatedOn($db, (string) $h->id) : [];
        $before = $this->state($db, 'spk_headers', (string) $h->id);
        if ($db->update("update spk_headers set status = '{$to}'{$extra} where id = ? and version = ?", [$h->id, $expected]) === 0) {
            throw Concurrency::conflict();
        }
        $this->audit->record($db, $action, 'spk', (string) $h->id, $before, $this->state($db, 'spk_headers', (string) $h->id), [], (string) $h->plant_id);
        $this->cancelUnplanned($db, $generated, (string) $h->plant_id);

        return $this->respondSpk($db, (string) $h->id);
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed> column values in insert order
     */
    private function checkedLine(EoraPostgresConnection $db, stdClass $h, array $line, int $i): array
    {
        $wo = $db->selectOne('select id, wo_no, plant_id, status, routing_version_id from work_orders where id = ?', [strtolower((string) $line['workOrderId'])]);
        if ($wo === null || (string) $wo->plant_id !== (string) $h->plant_id || ! in_array($wo->status, ['RELEASED', 'IN_PROGRESS'], true)) {
            throw ValidationException::withMessages(["lines.{$i}.workOrderId" => 'Choose a released or in-production work order of this plant.']);
        }
        if (bccomp(SpkHours::num($line['plannedQty']), '0', 6) <= 0) {
            throw ValidationException::withMessages(["lines.{$i}.plannedQty" => 'Enter a quantity above zero.']);
        }
        $op = $db->selectOne('select id, std_setup_minutes from routing_operations where id = ? and routing_version_id = ? and work_center_id = ?',
            [strtolower((string) $line['routingOperationId']), $wo->routing_version_id, $h->work_center_id])
            ?? throw ValidationException::withMessages(["lines.{$i}.routingOperationId" => "Choose an operation of {$wo->wo_no} on this line."]);
        $db->selectOne("select 1 as ok from machines where id = ? and work_center_id = ? and status = 'ACTIVE'", [strtolower((string) $line['machineId']), $h->work_center_id])
            ?? throw ValidationException::withMessages(["lines.{$i}.machineId" => 'Choose an active machine of this line.']);
        $shift = isset($line['shiftId']) ? strtolower((string) $line['shiftId']) : null;
        if ($shift !== null && ! in_array($shift, array_column($this->shifts->shiftsOn($db, (string) $h->plant_id, (string) $h->production_date), 'id'), true)) {
            throw ValidationException::withMessages(["lines.{$i}.shiftId" => 'Choose a shift that runs on this day in the calendar in force.']);
        }

        return [
            'work_order_id' => (string) $wo->id,
            'routing_operation_id' => (string) $op->id,
            'machine_id' => strtolower((string) $line['machineId']),
            'shift_id' => $shift,
            'planned_qty' => (string) $line['plannedQty'],
            'priority' => (int) $line['priority'],
            'setup_minutes' => isset($line['setupMinutes']) ? (string) $line['setupMinutes'] : (string) $op->std_setup_minutes,
            'qc_sample_minutes' => isset($line['qcSampleMinutes']) ? (string) $line['qcSampleMinutes'] : '5',
            'note' => self::optionalText($line['note'] ?? null),
        ];
    }

    /**
     * Line keys this draft may continue, with the line each carries over from: its own lines and those of the SPK it revises.
     *
     * @return array<string, ?string>
     */
    private function knownKeys(EoraPostgresConnection $db, stdClass $h): array
    {
        $rows = $db->select('select line_key, carried_from_key from spk_lines where spk_id = ? or spk_id = ?::uuid', [$h->id, $h->previous_id]);

        return array_column(array_map(static fn (stdClass $r) => ['k' => (string) $r->line_key, 'c' => $r->carried_from_key === null ? null : (string) $r->carried_from_key], $rows), 'c', 'k');
    }

    /**
     * A line production started keeps its work order, operation, machine, setup and QC sample minutes (only quantity,
     * priority, shift and note change); its quantity never goes below the good + NG posted on it (doc 38 §3, §10 #4).
     *
     * @param  array<string, mixed>  $row
     */
    private function keepsProgress(SpkProgress $progress, array $row, int $i): void
    {
        $started = $progress->started;
        if ($started !== null && [$started['workOrderId'], $started['routingOperationId'], $started['machineId']] !== [$row['work_order_id'], $row['routing_operation_id'], $row['machine_id']]) {
            throw ValidationException::withMessages(["lines.{$i}.workOrderId" => 'Production started this line: keep its work order, operation and machine. Add a new line for other work.']);
        }
        if ($started !== null && (bccomp(SpkHours::num($row['setup_minutes']), SpkHours::num($started['setupMinutes']), 2) !== 0
            || bccomp(SpkHours::num($row['qc_sample_minutes']), SpkHours::num($started['qcSampleMinutes']), 2) !== 0)) {
            throw ValidationException::withMessages(["lines.{$i}.setupMinutes" => "Production started this line: keep its setup ({$started['setupMinutes']} min) and QC sample ({$started['qcSampleMinutes']} min) minutes."]);
        }
        $done = $progress->posted();
        if (bccomp(SpkHours::num($row['planned_qty']), SpkHours::num($done), 6) < 0) {
            throw ValidationException::withMessages(["lines.{$i}.plannedQty" => "Production already posted {$done} good and NG pieces on this line: plan at least that many."]);
        }
    }

    /** Before release: no line plans less than was posted on it, and a revision keeps every line production started (doc 38 §3). */
    private function checkProgress(EoraPostgresConnection $db, stdClass $h): void
    {
        $lines = $db->select('select line_no, line_key, trim_scale(planned_qty)::text as planned_qty, work_order_id, routing_operation_id, machine_id, setup_minutes, qc_sample_minutes
                                from spk_lines where spk_id = ? order by line_no', [$h->id]);
        $progress = SpkProgress::of($db, SpkProgress::keys($lines));
        // a run may have started on the released SPK after this draft was saved: each line still runs what it started
        $changed = array_values(array_filter($lines, static function (stdClass $l) use ($progress): bool {
            $s = $progress[(string) $l->line_key]->started;

            return $s !== null && ([$s['workOrderId'], $s['routingOperationId'], $s['machineId']] !== [(string) $l->work_order_id, (string) $l->routing_operation_id, (string) $l->machine_id]
                || bccomp(SpkHours::num($s['setupMinutes']), SpkHours::num((string) $l->setup_minutes), 2) !== 0
                || bccomp(SpkHours::num($s['qcSampleMinutes']), SpkHours::num((string) $l->qc_sample_minutes), 2) !== 0);
        }));
        if ($changed !== []) {
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Started line changed',
                'Production started line '.implode(', ', array_map(static fn (stdClass $l) => (string) $l->line_no, $changed)).' since this draft was saved. Keep its work order, operation, machine, setup and QC sample minutes, save and release again.');
        }
        $short = array_values(array_filter($lines, static fn (stdClass $l) => bccomp(SpkHours::num($l->planned_qty), SpkHours::num($progress[(string) $l->line_key]->posted()), 6) < 0));
        if ($short !== []) {
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Planned below posted',
                'Line '.implode(', ', array_map(static fn (stdClass $l) => (string) $l->line_no, $short)).' plans fewer pieces than production already posted on it. Raise its quantity and save before releasing.');
        }
        if ($h->previous_id === null) {
            return;
        }
        $previous = $db->select(
            "select p.line_key, w.wo_no from spk_lines p join work_orders w on w.id = p.work_order_id join machines m on m.id = p.machine_id
              where p.spk_id = ? and w.status in ('RELEASED', 'IN_PROGRESS') and m.status = 'ACTIVE' and m.work_center_id = ?
                and not exists (select 1 from spk_lines y where y.spk_id = ? and y.line_key = p.line_key)",
            [$h->previous_id, $h->work_center_id, $h->id],
        );
        $dropped = array_values(array_filter($previous, static fn (stdClass $p) => SpkProgress::of($db, [(string) $p->line_key])[(string) $p->line_key]->runs > 0));
        if ($dropped !== []) {
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Started line removed',
                'Production started '.implode(', ', array_unique(array_map(static fn (stdClass $p) => (string) $p->wo_no, $dropped))).' on the released SPK. Keep its line in the revision; you may lower its quantity down to what was posted.');
        }
    }

    /** `SPK-<company code>-<DDMMYY>-<0001>` from the daily series of the company on the plant's release day (no gapless promise, D-049). */
    private function nextNumber(EoraPostgresConnection $db, stdClass $h): string
    {
        $company = (string) $db->selectOne('select c.code from plants p join companies c on c.id = p.company_id where p.id = ?', [$h->plant_id])->code;
        $day = $this->today($db, (string) $h->plant_id);
        $namespace = 'SPK-'.$company;
        if (strlen($namespace) > 26) {
            throw new DomainProblem(409, 'SPK_NUMBER_UNAVAILABLE', 'Company code too long', 'The company code is too long for SPK numbers. Use a code of at most 20 characters.');
        }
        $number = (int) $db->selectOne(
            'insert into daily_lot_counters (tenant_id, namespace, day, last_no) values ((select c.tenant from ctx_api.context() c), ?, ?, 1)
             on conflict (tenant_id, namespace, day) do update set last_no = daily_lot_counters.last_no + 1 returning last_no',
            [$namespace, $day],
        )->last_no;
        if ($number > 9999) {
            throw new DomainProblem(409, 'SPK_NUMBER_UNAVAILABLE', 'Daily SPK numbers used up', 'This company has released 9,999 SPKs today. Release the next one tomorrow.');
        }

        return sprintf('%s-%s-%04d', $namespace, (new DateTimeImmutable($day))->format('dmy'), $number);
    }

    private function visible(EoraPostgresConnection $db, string $spk, bool $lock = false): stdClass
    {
        $scopes = $this->authorizer->requireAnyOf($db, [self::VIEW, self::CREATE]);
        $id = $this->existing($db, 'spk_headers', $spk);
        $h = $db->selectOne('select h.*, h.production_date::text as production_date, p.company_id from spk_headers h join plants p on p.id = h.plant_id where h.id = ?'
            .($lock ? ' for update of h' : ''), [$id]) ?? throw new NotFoundHttpException;
        if (! array_filter($scopes, static fn (Scope $s) => $s->covers(Scope::plant((string) $h->plant_id, (string) $h->company_id)))) {
            throw new NotFoundHttpException;
        }

        return $h;
    }

    /** @param  list<string>  $statuses */
    private function writable(EoraPostgresConnection $db, string $spk, array $statuses, string $permission): stdClass
    {
        $h = $this->visible($db, $spk, true);
        $this->authorizer->authorize($db, $permission, Scope::plant((string) $h->plant_id, (string) $h->company_id));
        if (! in_array($h->status, $statuses, true)) {
            throw new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'SPK status does not allow this', 'This is possible on a '.strtolower(implode(' or ', $statuses)).' SPK only.');
        }

        return $h;
    }

    /** The shift calendar in force at the plant on the day: the plant's own before the tenant's, latest version (BusinessCalendar). */
    private function shiftCalendar(EoraPostgresConnection $db, string $plant, string $day): ?string
    {
        $row = $db->selectOne(
            'select id from shift_calendars where (plant_id = ? or plant_id is null) and effective_from <= ?::date order by (plant_id is null), effective_from desc limit 1',
            [$plant, $day],
        );

        return $row === null ? null : (string) $row->id;
    }

    private function today(EoraPostgresConnection $db, string $plant): string
    {
        return $this->calendar->resolve($db, $plant, new DateTimeImmutable)->calendarDate;
    }

    /**
     * Generated work orders (D-139) planned on this SPK.
     *
     * @return list<string>
     */
    private function generatedOn(EoraPostgresConnection $db, string $spk): array
    {
        return array_values(array_map(static fn (stdClass $r) => (string) $r->work_order_id, $db->select(
            'select distinct l.work_order_id from spk_lines l join spk_generated_orders g on g.work_order_id = l.work_order_id where l.spk_id = ?', [$spk])));
    }

    /**
     * A generated WO that no SPK in force or in draft plans any more (superseded history does not count) is cancelled while nothing was issued or run for it (D-139), when the
     * planner may cancel released work orders; otherwise it stays for the planner to plan or cancel.
     *
     * @param  list<string>  $orders
     */
    private function cancelUnplanned(EoraPostgresConnection $db, array $orders, string $plant): void
    {
        foreach ($orders as $wo) {
            if ($db->selectOne("select 1 as planned from spk_lines l join spk_headers h on h.id = l.spk_id where l.work_order_id = ? and h.status in ('DRAFT', 'RELEASED', 'CLOSED') limit 1", [$wo]) === null
                && (bool) $db->selectOne("select public.eora_actor_may('planning.wo.post', ?::uuid) as ok", [$plant])->ok) {
                $this->workOrders->cancelGenerated($db, $wo, 'No SPK plans it any more (Generate SPK).');
            }
        }
    }

    private function respondSpk(EoraPostgresConnection $db, string $id, int $status = 200): JsonResponse
    {
        $row = $this->detail($db, $id);

        return Concurrency::withVersion(response()->json(['data' => $row], $status), (int) $row['version']);
    }

    /**
     * One SPK as the screen reads it: header, lines with hours and plan vs actual, load per machine, revisions.
     *
     * @return array<string, mixed>
     */
    private function detail(EoraPostgresConnection $db, string $id): array
    {
        $row = $this->rows->find($db, new SpkQuery, $id) ?? throw new LogicException('Written row not visible.');
        $lines = $db->select(
            'select l.id, l.line_no, l.work_order_id, w.wo_no, w.status as wo_status, i.code as item_code, i.name as item_name, trim_scale(w.qty)::text as wo_qty,
                    u.code as uom_code, w.due_date::text as due_date, l.routing_operation_id, o.op_seq, pt.name as process_name,
                    (select count(*) from routing_operations x where x.routing_version_id = o.routing_version_id) as op_count,
                    l.machine_id, m.code as machine_code, m.name as machine_name, l.shift_id, s.code as shift_code,
                    trim_scale(l.planned_qty)::text as planned_qty, l.priority, trim_scale(l.setup_minutes)::text as setup_minutes,
                    trim_scale(l.qc_sample_minutes)::text as qc_sample_minutes, l.note,
                    trim_scale(o.std_good_output_per_hour)::text as sph, trim_scale(o.std_cycle_seconds)::text as cycle_seconds, o.cycle_basis, o.parts_per_cycle,
                    v.paired_item_id, pi.code as paired_item_code, pi.name as paired_item_name, l.line_key, l.carried_from_key,
                    (select h2.spk_no from spk_lines c join spk_headers h2 on h2.id = c.spk_id
                      where c.line_key = l.carried_from_key and h2.status = \'CLOSED\' limit 1) as carried_from_spk
               from spk_lines l join work_orders w on w.id = l.work_order_id join items i on i.id = w.item_id join uoms u on u.id = w.uom_id
               left join routing_versions v on v.id = w.routing_version_id left join items pi on pi.id = v.paired_item_id
               join routing_operations o on o.id = l.routing_operation_id join process_types pt on pt.id = o.process_type_id
               join machines m on m.id = l.machine_id left join shifts s on s.id = l.shift_id
              where l.spk_id = ? order by l.priority, l.line_no',
            [$id],
        );
        /** @var array<string, array{machineId: string, machineCode: string, machineName: string, hours: string, notCalculable: int, shifts: array<string, array{shiftId: ?string, shiftCode: ?string, hours: string}>}> $load */
        $load = [];
        $progress = SpkProgress::of($db, SpkProgress::keys($lines));
        $row['lines'] = array_map(static function (stdClass $l) use (&$load, $progress): array {
            $sph = SpkHours::sph($l);
            // a paired blanking WO plans pieces per side while SPH counts both sides' good output (D-130, as MPS capacity does)
            $runQty = $l->paired_item_id === null ? (string) $l->planned_qty : bcmul(SpkHours::num($l->planned_qty), '2', 6);
            $hours = SpkHours::hours($sph, $runQty, (string) $l->setup_minutes, (string) $l->qc_sample_minutes);
            $key = (string) $l->machine_id;
            $load[$key] ??= ['machineId' => $key, 'machineCode' => (string) $l->machine_code, 'machineName' => (string) $l->machine_name, 'hours' => '0', 'notCalculable' => 0, 'shifts' => []];
            // one bucket per shift of the machine (lines without a shift share one bucket): each bucket is held to one shift's hours
            $bucket = (string) ($l->shift_id ?? '');
            $load[$key]['shifts'][$bucket] ??= ['shiftId' => $l->shift_id, 'shiftCode' => $l->shift_code, 'hours' => '0'];
            if ($hours === null) {
                $load[$key]['notCalculable']++;
            } else {
                $load[$key]['hours'] = bcadd(SpkHours::num($load[$key]['hours']), SpkHours::num($hours), 6);
                $load[$key]['shifts'][$bucket]['hours'] = bcadd(SpkHours::num($load[$key]['shifts'][$bucket]['hours']), SpkHours::num($hours), 6);
            }

            return [
                'id' => (string) $l->id, 'lineNo' => (int) $l->line_no, 'workOrderId' => (string) $l->work_order_id, 'workOrderCode' => (string) $l->wo_no,
                'workOrderStatus' => (string) $l->wo_status, 'itemCode' => (string) $l->item_code, 'itemName' => (string) $l->item_name,
                // the second part a paired work order makes on the same strokes, as many as planned of each (D-164 R-8)
                'pairedItemCode' => $l->paired_item_code === null ? null : (string) $l->paired_item_code,
                'pairedItemName' => $l->paired_item_name === null ? null : (string) $l->paired_item_name,
                'workOrderQty' => (string) $l->wo_qty, 'uomCode' => (string) $l->uom_code, 'dueDate' => (string) $l->due_date,
                'routingOperationId' => (string) $l->routing_operation_id, 'opSeq' => (int) $l->op_seq, 'opCount' => (int) $l->op_count,
                'processName' => (string) $l->process_name, 'machineId' => (string) $l->machine_id, 'machineCode' => (string) $l->machine_code,
                'machineName' => (string) $l->machine_name, 'shiftId' => $l->shift_id, 'shiftCode' => $l->shift_code,
                'plannedQty' => (string) $l->planned_qty, 'priority' => (int) $l->priority, 'setupMinutes' => (string) $l->setup_minutes,
                'qcSampleMinutes' => (string) $l->qc_sample_minutes, 'note' => $l->note, 'sph' => $sph,
                'hours' => $hours === null ? null : SpkHours::round3($hours),
                'lineKey' => (string) $l->line_key, 'carriedFromSpk' => $l->carried_from_spk,
                // plan vs actual (slice 3): what the runs started from this line posted, and what is left
                'progress' => $progress[(string) $l->line_key]->toArray((string) $l->planned_qty),
            ];
        }, $lines);
        $perShift = $db->selectOne('select trim_scale(available_hours_per_shift)::text as hours from work_centers where id = ?', [$row['workCenterId']])->hours;
        $row['hoursPerShift'] = $perShift;
        // hours of each shift that day (D-142 C-3): the shift's work hours capped by the line's hours per shift
        $dayShifts = array_column($this->shifts->shiftsOn($db, (string) $row['plantId'], (string) $row['productionDate']), 'workHours', 'id');
        $capOf = static fn (?string $shift): ?string => ShiftCalendar::capacity($shift === null ? null : ($dayShifts[$shift] ?? null), $perShift === null ? null : SpkHours::num($perShift));
        // a machine is overloaded when any one of its shifts is: pooling shifts would hide an over-full shift (doc 38 §3)
        $row['machineLoad'] = array_values(array_map(static function (array $m) use ($capOf): array {
            $shifts = array_values(array_map(static function (array $b) use ($capOf): array {
                $hours = SpkHours::num($b['hours']);
                $cap = $capOf($b['shiftId'] ?? null);

                return ['shiftId' => $b['shiftId'] ?? null, 'shiftCode' => $b['shiftCode'] ?? null, 'hours' => SpkHours::round3($hours),
                    'capacityHours' => $cap === null ? null : SpkHours::round3($cap),
                    'balanceHours' => $cap === null ? null : SpkHours::round3(bcsub($cap, $hours, 6)),
                    'overloaded' => $cap !== null && bccomp($hours, $cap, 6) > 0];
            }, $m['shifts']));
            $caps = array_column($shifts, 'capacityHours');
            $capacity = $caps === [] || in_array(null, $caps, true) ? null : array_reduce($caps, static fn (string $sum, string $c): string => bcadd($sum, SpkHours::num($c), 6), '0');
            $hours = SpkHours::num($m['hours']);

            return ['machineId' => $m['machineId'], 'machineCode' => $m['machineCode'], 'machineName' => $m['machineName'],
                'hours' => SpkHours::round3($hours), 'notCalculableLines' => $m['notCalculable'],
                'capacityHours' => $capacity === null ? null : SpkHours::round3(SpkHours::num($capacity)),
                'balanceHours' => $capacity === null ? null : SpkHours::round3(bcsub(SpkHours::num($capacity), $hours, 6)),
                'overloaded' => in_array(true, array_column($shifts, 'overloaded'), true), 'shifts' => $shifts];
        }, $load));
        $row['revisions'] = array_map(static fn (stdClass $r) => ['id' => (string) $r->id, 'revision' => (int) $r->revision, 'status' => (string) $r->status,
            'reason' => $r->revision_reason], $db->select(
                'select id, revision, status, revision_reason from spk_headers where plant_id = ? and work_center_id = ? and production_date = ?::date
                  order by revision, created_at',
                [$row['plantId'], $row['workCenterId'], $row['productionDate']],
            ));

        return $row;
    }
}
