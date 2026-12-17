<?php

declare(strict_types=1);

namespace App\Platform\Access\Http;

use App\Platform\Audit\AuditRecorder;
use App\Platform\Auth\Mfa\Mfa;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Inbox\Notifier;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Single-operator mode (A19, doc 55, D-167): the Supervisor of a tenant approves their own work while it is on.
 *
 * Every member reads the state (S-7: the screen reminds the Supervisor when someone else could check). Only a holder of
 * the built-in role SUP at tenant scope switches it, with a reason and a code at most 15 minutes old (S-1); the database
 * guard checks the role again. Each change is audited and every TENANT_ADMIN, SUP and CSA member is told.
 */
final class OperatorModeController
{
    public function __construct(private readonly AuditRecorder $audit, private readonly Notifier $notifier, private readonly Mfa $mfa) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->state($this->db())]);
    }

    /** Switch it on or off: `{enabled, reason}`. 409 when it already is; 403 for anyone but a Supervisor of the whole tenant. */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $db = $this->db();
        if (! (bool) $db->selectOne('select eora_is_supervisor((select c.actor from ctx_api.context() c)) as yes')->yes) {
            throw new DomainProblem(403, 'FORBIDDEN', 'Forbidden', 'Only a Supervisor of the whole company switches single-operator mode.');
        }
        $this->mfa->requireRecent();
        $enabled = (bool) $data['enabled'];
        $reason = trim((string) $data['reason']);
        $before = $this->state($db);

        try {
            $id = (string) $db->selectOne(
                'insert into single_operator_mode_changes (tenant_id, enabled, reason, changed_by, changed_at)
                 values ((select c.tenant from ctx_api.context() c), ?, ?, (select c.actor from ctx_api.context() c), now()) returning id',
                [$enabled, $reason],
            )->id;
        } catch (QueryException $e) {
            throw match ((string) $e->getCode()) {
                '23514' => new DomainProblem(409, 'INVALID_STATE_TRANSITION', 'Nothing to change', 'Single-operator mode is already '.($enabled ? 'on' : 'off').'.'),
                '42501' => new DomainProblem(403, 'FORBIDDEN', 'Forbidden', 'Only a Supervisor of the whole company switches single-operator mode.'),
                default => $e,
            };
        }
        $after = $this->state($db);
        $tenant = (string) $db->selectOne('select c.tenant from ctx_api.context() c')->tenant;
        $event = $this->audit->record($db, $enabled ? 'single_operator_mode.enabled' : 'single_operator_mode.disabled', 'tenant', $tenant,
            ['enabled' => $before['enabled']], ['enabled' => $after['enabled']], ['changeId' => $id]);
        $this->notifier->singleOperatorModeChanged($db, $event, $enabled, $reason);

        return response()->json(['data' => $after]);
    }

    /**
     * @return array{enabled: bool, changedAt: ?string, changedBy: ?string, reason: ?string, canChange: bool, otherCheckers: int}
     */
    private function state(EoraPostgresConnection $db): array
    {
        $last = $db->selectOne(
            'select s.enabled, s.changed_at, s.reason, u.display_name
               from single_operator_mode_changes s left join users u on u.id = s.changed_by
              order by s.changed_at desc, s.id desc limit 1',
        );
        // S-7: active members other than the actor holding SUP or CSA (TENANT_ADMIN alone does not count)
        $others = (int) $db->selectOne(
            "select count(distinct m.user_id) as n
               from memberships m
               join role_assignments ra on ra.tenant_id = m.tenant_id and ra.membership_id = m.id and ra.revoked_at is null
                                       and ra.valid_from <= now() and (ra.valid_until is null or ra.valid_until > now())
               join roles r on r.tenant_id = ra.tenant_id and r.id = ra.role_id and r.template_code in ('SUP', 'CSA')
              where m.status = 'ACTIVE' and m.user_id <> (select c.actor from ctx_api.context() c)",
        )->n;

        return [
            'enabled' => $last === null ? false : (bool) $last->enabled,
            'changedAt' => $last?->changed_at !== null ? (string) $last->changed_at : null,
            'changedBy' => $last?->display_name !== null ? (string) $last->display_name : null,
            'reason' => $last?->reason !== null ? (string) $last->reason : null,
            'canChange' => (bool) $db->selectOne('select eora_is_supervisor((select c.actor from ctx_api.context() c)) as yes')->yes,
            'otherCheckers' => $others,
        ];
    }

    private function db(): EoraPostgresConnection
    {
        $db = DB::connection();

        return $db instanceof EoraPostgresConnection ? $db : throw new LogicException('Single-operator mode requires the EORA PostgreSQL connection.');
    }
}
