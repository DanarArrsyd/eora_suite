<?php

declare(strict_types=1);

namespace App\Platform\Auth\Mfa;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Operator command for an account that lost its phone and its recovery codes when no other administrator can reset it
 * (D-158): the authenticator is forgotten and every session ends; the account sets up a new one at its next sign-in. The
 * reset is a security event (`auth.mfa_operator_reset`) in every tenant of the account.
 */
final class ResetMfa extends Command
{
    protected $signature = 'eora:mfa:reset {email : E-mail address of the account} {--force : Do not ask for confirmation}';

    protected $description = 'Forget the authenticator of an account that lost its phone and recovery codes';

    public function handle(): int
    {
        $email = $this->argument('email');
        if (! is_string($email) || ($this->option('force') !== true && ! $this->confirm("Reset two-step sign-in of {$email}? Make sure this person really asked for it."))) {
            $this->warn('Nothing was changed.');

            return self::FAILURE;
        }
        if (DB::connection('pgsql_provisioner')->selectOne('select auth_api.mfa_operator_reset(?) as r', [$email])->r !== 'OK') {
            $this->error("{$email} has no authenticator.");

            return self::FAILURE;
        }
        $this->info("Two-step sign-in of {$email} is reset. Every session has ended; the next sign-in sets up a new authenticator.");

        return self::SUCCESS;
    }
}
