<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\People\Accounts;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class MakeAdmin extends Command
{
    protected $signature = 'hub:admin
        {email? : The address of the account. Lists the administrators when omitted}
        {--revoke : Take the right away instead of giving it}';

    protected $description = 'Make an account an administrator: it may change the rules of the package registry and look after the server';

    public function handle(Accounts $accounts): int
    {
        if (($email = $this->argument('email')) === null) {
            $admins = User::where('is_admin', true)->orderBy('email')->pluck('email');
            $this->line($admins->isEmpty() ? 'No administrators yet.' : $admins->implode("\n"));

            return self::SUCCESS;
        }

        $user = User::where('email', strtolower($email))->first();

        if ($user === null) {
            $this->error("No account uses {$email}.");

            return self::FAILURE;
        }

        try {
            $accounts->setAdmin($user, ! $this->option('revoke'), null);
        } catch (ValidationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info($this->option('revoke') ? "{$user->email} is no longer an administrator." : "{$user->email} is an administrator.");

        return self::SUCCESS;
    }
}
