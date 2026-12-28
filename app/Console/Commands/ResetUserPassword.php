<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesPassword;
use App\Enums\AuditAction;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Security\Sessions;
use Illuminate\Console\Command;

class ResetUserPassword extends Command
{
    use ResolvesPassword;

    protected $signature = 'hub:reset-password
        {email : The address of the account}
        {--password-stdin : Read the new password from standard input}';

    protected $description = 'Set a new password for an account and sign it out everywhere, when the reset e-mail cannot be sent';

    public function handle(Sessions $sessions, AuditLog $audit): int
    {
        $user = User::where('email', strtolower((string) $this->argument('email')))->first();

        if ($user === null) {
            $this->error('There is no account with that address.');

            return self::FAILURE;
        }

        $resolved = $this->resolvePassword();

        if ($resolved === null) {
            return self::FAILURE;
        }

        [$password, $generated] = $resolved;

        $user->forceFill(['password' => $password])->save();

        // Whoever is signed in with the old password must not stay signed in
        $sessions->endOthers($user);
        $audit->record(AuditAction::PasswordReset, $user);

        $this->info("The password of {$user->email} is changed.");

        if ($user->accessTokens()->exists() || $user->sshKeys()->exists()) {
            $this->line('Its access tokens and SSH keys still work: revoke them in Settings if they may be known to others.');
        }

        if ($user->hasTwoFactor()) {
            $this->line("It still asks for a second factor. If that is lost too: hub:reset-two-factor {$user->email}");
        }

        if ($generated) {
            $this->line("Password: {$password}");
        }

        return self::SUCCESS;
    }
}
