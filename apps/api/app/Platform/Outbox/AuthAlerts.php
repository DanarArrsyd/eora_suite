<?php

declare(strict_types=1);

namespace App\Platform\Outbox;

use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Messages\Message;
use stdClass;

/** What the consumers of events from the auth functions share: which event to trust, and whom to tell (doc 25 §2.3, R-44). */
final class AuthAlerts
{
    /** The account the event is about. Anything but $type from `auth_web` is refused and recorded as `outbox.untrusted_event`. */
    public static function user(EoraPostgresConnection $db, stdClass $event, string $type): ?string
    {
        $payload = json_decode((string) $event->payload, true);
        $user = is_array($payload) && is_string($payload['user_id'] ?? null) ? $payload['user_id'] : '';
        if ($event->source === 'auth_web' && $event->event_type === $type
            && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $user) === 1) {
            return $user;
        }
        $db->insert(
            "insert into security_events (tenant_id, source, action, resource, requested_id, detail_code)
             values ((select c.tenant from ctx_api.context() c), 'app', 'outbox.untrusted_event', 'outbox_events', ?, 'REFUSED')",
            [str_replace('-', '', (string) $event->id)],
        );

        return null;
    }

    public static function name(EoraPostgresConnection $db, string $user): string
    {
        return (string) ($db->selectOne('select display_name from users where id = ?', [$user])->display_name ?? 'A member');
    }

    /** When it happened, on the tenant's clock. */
    public static function at(EoraPostgresConnection $db, stdClass $event): string
    {
        return (string) $db->selectOne("select to_char(e.occurred_at at time zone t.timezone, 'YYYY-MM-DD HH24:MI') || ' (' || t.timezone || ')' as at
                                          from outbox_events e join tenants t on t.id = e.tenant_id where e.id = ?", [$event->id])->at;
    }

    /** The ACTIVE administrators (`core.users_roles.post`) and the ACTIVE account itself, one inbox row each. */
    public static function send(EoraPostgresConnection $db, stdClass $event, string $user, string $kind, Message $message): void
    {
        $db->insert(
            "insert into inbox_notifications (tenant_id, membership_id, user_id, event_id, kind, severity, title, body, message_key, params)
             select distinct on (m.id) m.tenant_id, m.id, m.user_id, ?::uuid, ?, 'WARNING', ?, ?, ?, ?::jsonb
               from memberships m
              where m.status = 'ACTIVE'
                and (m.user_id = ?
                     or exists (select 1 from role_assignments ra
                                  join role_permissions rp on rp.tenant_id = ra.tenant_id and rp.role_id = ra.role_id
                                                           and rp.permission_code = 'core.users_roles.post'
                                 where ra.tenant_id = m.tenant_id and ra.membership_id = m.id and ra.revoked_at is null
                                   and ra.valid_from <= now() and (ra.valid_until is null or ra.valid_until > now())))",
            [$event->id, $kind, ...$message->inbox(), $user],
        );
    }
}
