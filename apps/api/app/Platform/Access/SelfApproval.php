<?php

declare(strict_types=1);

namespace App\Platform\Access;

use App\Platform\Database\EoraPostgresConnection;

/**
 * Single-operator mode (A19, doc 55, D-167): while a tenant has it on, the Supervisor (built-in role SUP at tenant scope)
 * may approve, release and post their own work at every second-person check except SoD-06. The database decides it
 * (`eora_self_approval_ok`, migration 007400); the API asks the same function so its early refusals agree.
 */
final class SelfApproval
{
    /** The signed actor may decide their own work now. */
    public function allowed(EoraPostgresConnection $db): bool
    {
        return (bool) $db->selectOne('select eora_self_approval_ok() as ok')->ok;
    }

    /** Records that the signed actor decided their own work (S-3); false when the mode does not allow it. */
    public function note(EoraPostgresConnection $db, string $subjectType, string $subjectId): bool
    {
        return (bool) $db->selectOne('select eora_note_self_approval(?, ?::uuid) as ok', [$subjectType, strtolower($subjectId)])->ok;
    }
}
