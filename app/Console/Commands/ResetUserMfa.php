<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Auth\TotpMfa;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Break-glass reset for a user who lost both their authenticator and recovery codes.
 * Server access is required (no web endpoint), the reason is audited and every session
 * of the user is ended. They set MFA up again at their next sign-in.
 *
 *   php artisan uhc:mfa-reset someone@uhc.example.com --reason="Lost phone, identity checked in person"
 */
class ResetUserMfa extends Command
{
    protected $signature = 'uhc:mfa-reset {email} {--reason= : Why (required, stored in the audit log)}';

    protected $description = 'Turn off two-step verification for a user (identity must be verified first)';

    public function handle(TotpMfa $mfa): int
    {
        $reason = trim((string) $this->option('reason'));
        if ($reason === '') {
            $this->error('A --reason is required.');

            return self::INVALID;
        }

        $user = User::where('email', mb_strtolower(trim((string) $this->argument('email'))))->first();
        if (! $user) {
            $this->error('No user with that email.');

            return self::FAILURE;
        }

        $mfa->disable($user, 'auth.mfa_reset_by_operator', $reason);
        DB::table('sessions')->where('user_id', $user->id)->delete();

        $this->info("Two-step verification reset for {$user->email}. They must set it up again at next sign-in.");

        return self::SUCCESS;
    }
}
