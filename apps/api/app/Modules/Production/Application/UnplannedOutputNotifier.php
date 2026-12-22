<?php

declare(strict_types=1);

namespace App\Modules\Production\Application;

use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Messages\Message;
use App\Platform\Outbox\OutboxConsumer;
use DateTimeImmutable;
use stdClass;

/**
 * Output without a work order (A15, doc 49 §4 step 5, D-162): a new report is told to everyone who may review it at its
 * plant (`production.unplanned.review` and `.view`), except its reporter; the review is told to the reporter. Runs from the
 * outbox relay, once per event (processed_events).
 */
final class UnplannedOutputNotifier implements OutboxConsumer
{
    public function name(): string
    {
        return 'unplanned_output_notifier';
    }

    public function handle(EoraPostgresConnection $db, stdClass $event): void
    {
        if ($event->source !== 'app' || ! in_array($event->event_type, ['production.unplanned_reported', 'production.unplanned_reviewed'], true)) {
            return;
        }
        $r = $db->selectOne(
            'select r.id, r.plant_id, r.report_no, r.reason_code, r.review_due_date::text as due, r.reported_by, r.review_status, r.review_note, i.code as item_code,
                    trim_scale(w.qty)::text as qty, u.code as uom, wc.code as work_center, ur.display_name as reporter, uv.display_name as reviewer
               from unplanned_output_reports r join work_orders w on w.id = r.work_order_id join items i on i.id = w.item_id join uoms u on u.id = i.base_uom_id
               join work_centers wc on wc.id = r.work_center_id left join users ur on ur.id = r.reported_by left join users uv on uv.id = r.reviewed_by where r.id = ?',
            [(string) $event->aggregate_id],
        );
        if ($r === null) {
            return;
        }
        $link = '/production/unplanned-output?report='.$r->id;
        if ($event->event_type === 'production.unplanned_reported') {
            $message = Message::of('inbox.unplannedReported', [
                'report' => (string) $r->report_no, 'item' => (string) $r->item_code, 'person' => (string) ($r->reporter ?? 'Production'), 'qty' => (string) $r->qty, 'unit' => (string) $r->uom,
                'workCenter' => (string) $r->work_center, 'reason' => (string) $r->reason_code, 'due' => (new DateTimeImmutable((string) $r->due))->format('d M Y'),
            ]);
            $db->affectingStatement(
                "insert into inbox_notifications (tenant_id, membership_id, user_id, event_id, kind, severity, action_required, title, body, message_key, params, deep_link)
                 select m.tenant_id, m.id, m.user_id, ?::uuid, 'production.unplanned_reported', 'INFO', false, ?, ?, ?, ?::jsonb, ?
                   from memberships m
                   join role_assignments ra on ra.membership_id = m.id and ra.revoked_at is null and ra.valid_from <= now() and (ra.valid_until is null or ra.valid_until > now())
                   join role_permissions rp on rp.role_id = ra.role_id and rp.permission_code in ('production.unplanned.review', 'production.unplanned.view')
                  where m.status = 'ACTIVE' and m.user_id is distinct from ?::uuid
                    and (ra.scope_type = 'TENANT' or (ra.scope_type = 'PLANT' and ra.plant_id = ?::uuid)
                         or (ra.scope_type = 'COMPANY' and ra.company_id = (select p.company_id from plants p where p.id = ?::uuid)))
                  group by m.tenant_id, m.id, m.user_id
                 having count(distinct rp.permission_code) = 2",
                [(string) $event->id, ...$message->inbox(), $link, $r->reported_by, $r->plant_id, $r->plant_id],
            );

            return;
        }
        $accepted = $r->review_status === 'ACCEPTED';
        $noted = $r->review_note !== null;
        $message = Message::of('inbox.unplanned'.($accepted ? 'Accepted' : 'Correction').($noted ? 'Note' : ''),
            ['report' => (string) $r->report_no, 'person' => (string) ($r->reviewer ?? 'The reviewer')] + ($noted ? ['note' => (string) $r->review_note] : []));
        $db->affectingStatement(
            "insert into inbox_notifications (tenant_id, membership_id, user_id, event_id, kind, severity, action_required, title, body, message_key, params, deep_link)
             select m.tenant_id, m.id, m.user_id, ?::uuid, 'production.unplanned_reviewed', ?, false, ?, ?, ?, ?::jsonb, ?
               from memberships m where m.status = 'ACTIVE' and m.user_id = ?::uuid",
            [(string) $event->id, $accepted ? 'INFO' : 'WARNING', ...$message->inbox(),
                $link, $r->reported_by],
        );
    }
}
