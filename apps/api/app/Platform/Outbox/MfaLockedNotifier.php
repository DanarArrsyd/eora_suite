<?php

declare(strict_types=1);

namespace App\Platform\Outbox;

use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Messages\Message;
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
        AuthAlerts::send($db, $event, $user, 'access.mfa_locked', Message::of($exhausted ? 'inbox.mfaExhausted' : 'inbox.mfaLocked', ['person' => $name, 'at' => $at]));
    }
}
