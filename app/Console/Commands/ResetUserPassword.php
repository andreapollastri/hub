<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesPassword;
use App\Models\User;
use Illuminate\Console\Command;

class ResetUserPassword extends Command
{
    use ResolvesPassword;

    protected $signature = 'hub:reset-password
        {email : The address of the account}
        {--password-stdin : Read the new password from standard input}';

    protected $description = 'Set a new password for an account, when the reset e-mail cannot be sent';

    public function handle(): int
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

        $user->update(['password' => $password]);

        $this->info("The password of {$user->email} is changed.");

        if ($generated) {
            $this->line("Password: {$password}");
        }

        return self::SUCCESS;
    }
}
