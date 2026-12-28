<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesPassword;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ResetUserPassword extends Command
{
    use ResolvesPassword;

    protected $signature = 'hub:reset-password
        {email : The address of the account}
        {--password-stdin : Read the new password from standard input}';

    protected $description = 'Set a new password for an account and sign it out everywhere, when the reset e-mail cannot be sent';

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

        $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();

        // Whoever is signed in with the old password must not stay signed in
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))
                ->table(config('session.table', 'sessions'))
                ->where('user_id', $user->id)
                ->delete();
        }

        $this->info("The password of {$user->email} is changed.");

        if ($user->accessTokens()->exists()) {
            $this->line('Its access tokens still work: revoke them in Settings › Access tokens if they may be known to others.');
        }

        if ($generated) {
            $this->line("Password: {$password}");
        }

        return self::SUCCESS;
    }
}
