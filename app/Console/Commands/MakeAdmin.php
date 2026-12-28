<?php

namespace App\Console\Commands;

use App\Enums\AuditAction;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Console\Command;

class MakeAdmin extends Command
{
    protected $signature = 'hub:admin
        {email? : The address of the account. Lists the administrators when omitted}
        {--revoke : Take the right away instead of giving it}';

    protected $description = 'Make an account an administrator: it may change the rules of the package registry and look after the server';

    public function handle(AuditLog $audit): int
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

        if ($this->option('revoke') && User::where('is_admin', true)->whereKeyNot($user->id)->doesntExist()) {
            $this->error('This is the only administrator: make another account one first.');

            return self::FAILURE;
        }

        $user->forceFill(['is_admin' => ! $this->option('revoke')])->save();

        if ($user->wasChanged('is_admin')) {
            $audit->record($user->is_admin ? AuditAction::AdminGranted : AuditAction::AdminRevoked, $user);
        }

        $this->info($this->option('revoke') ? "{$user->email} is no longer an administrator." : "{$user->email} is an administrator.");

        return self::SUCCESS;
    }
}
