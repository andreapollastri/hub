<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Security\TwoFactor;
use Illuminate\Console\Command;
use Laravel\Passkeys\Actions\DeletePasskey;

class ResetTwoFactor extends Command
{
    protected $signature = 'hub:reset-two-factor {email : The address of the account}';

    protected $description = 'Take the second factor and the passkeys off an account, for somebody who lost their phone and their recovery codes';

    public function handle(TwoFactor $twoFactor, DeletePasskey $deletePasskey): int
    {
        $user = User::where('email', strtolower((string) $this->argument('email')))->first();

        if ($user === null) {
            $this->error('There is no account with that address.');

            return self::FAILURE;
        }

        $twoFactor->disable($user);
        $passkeys = $user->passkeys()->get()->each(fn ($passkey) => $deletePasskey($user, $passkey))->count();

        $this->info("{$user->email} signs in with the password alone now".($passkeys > 0 ? ", and {$passkeys} passkey(s) are gone" : '').'.');

        return self::SUCCESS;
    }
}
