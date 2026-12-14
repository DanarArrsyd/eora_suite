<?php

declare(strict_types=1);

namespace App\Platform\Outbox;

use App\Platform\Database\EoraPostgresConnection;
use stdClass;

/**
 * Wrong codes locked the two-step sign-in of an account (A4, D-158). Whoever sent them knew its password or used its open
 * session, so the account and the tenant administrators are told.
 */
final class MfaLockedNotifier implements OutboxConsumer
{
    public function name(): string
    {
        return 'mfa_locked_notifier';
    }

    public function handle(EoraPostgresConnection $db, stdClass $event): void
    {
        $user = AuthAlerts::user($db, $event, 'auth.mfa_locked');
        if ($user === null) {
            return;
        }
        $name = AuthAlerts::name($db, $user);
        $at = AuthAlerts::at($db, $event);
        $exhausted = (json_decode((string) $event->payload, true)['reason'] ?? null) === 'EXHAUSTED';
        AuthAlerts::send($db, $event, $user, 'access.mfa_locked', 'Two-step sign-in locked', $exhausted
            ? "Fifty wrong codes in a row were entered for {$name} by {$at}. Authenticator codes stay off until a recovery code is used or an administrator resets two-step sign-in. If this was not {$name}, reset the password."
            : "Ten wrong codes were entered for {$name} by {$at}. Codes work again after 15 minutes. If this was not {$name}, reset the password.");
    }
}
