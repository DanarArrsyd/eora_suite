<?php

declare(strict_types=1);

namespace App\Platform\Outbox;

use App\Platform\Database\EoraPostgresConnection;
use stdClass;

/**
 * Privileged-reset notification (doc 25 §2.3, D-B1-25, R-26/R-38/R-44): when a user who holds sensitive permissions in
 * this tenant resets the password, the tenant administrators (`core.users_roles.post`) and the user, each when ACTIVE
 * here, get one inbox notification — no secret, token or link. Only `auth.password_reset_consumed` from `auth_web` is
 * trusted; anything else is refused and recorded as `outbox.untrusted_event`.
 */
final class PrivilegedResetNotifier implements OutboxConsumer
{
    public function name(): string
    {
        return 'privileged_reset_notifier';
    }

    public function handle(EoraPostgresConnection $db, stdClass $event): void
    {
        $user = AuthAlerts::user($db, $event, 'auth.password_reset_consumed');
        if ($user === null) {
            return;
        }

        // privileged = effective sensitive permissions of the user's currently valid assignments here (D-B1-25)
        $privileged = $db->selectOne(
            'select 1 as yes
               from role_assignments ra
               join memberships m on m.tenant_id = ra.tenant_id and m.id = ra.membership_id and m.user_id = ?
               join role_permissions rp on rp.tenant_id = ra.tenant_id and rp.role_id = ra.role_id
               join permissions p on p.code = rp.permission_code and p.sensitive
              where ra.revoked_at is null and ra.valid_from <= now() and (ra.valid_until is null or ra.valid_until > now())
              limit 1',
            [$user],
        );
        if ($privileged === null) {
            return;
        }

        $name = AuthAlerts::name($db, $user);
        $at = AuthAlerts::at($db, $event);
        AuthAlerts::send($db, $event, $user, 'access.privileged_password_reset', 'Password reset on a privileged account',
            "The password of {$name} was reset at {$at}. If this was not expected, suspend the member in Administration → Users and contact support.");
    }
}
