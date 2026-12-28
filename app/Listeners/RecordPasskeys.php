<?php

namespace App\Listeners;

use App\Enums\AuditAction;
use App\Services\Audit\AuditLog;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Events\PasskeyVerified;

/**
 * What laravel/passkeys does, in the security log. Laravel finds these methods
 * by itself, from the events they take.
 */
class RecordPasskeys
{
    public function __construct(private readonly AuditLog $audit) {}

    public function handleRegistered(PasskeyRegistered $event): void
    {
        $this->audit->record(AuditAction::PasskeyAdded, $event->user, subject: $event->passkey->name);
    }

    public function handleDeleted(PasskeyDeleted $event): void
    {
        $this->audit->record(AuditAction::PasskeyRemoved, $event->user, subject: $event->passkey->name);
    }

    public function handleVerified(PasskeyVerified $event): void
    {
        if (request()->routeIs('passkey.login')) {
            // The same as typing the password: the pages that ask for it again can wait.
            session()->passwordConfirmed();
            $this->audit->record(AuditAction::SignedIn, $event->user, subject: 'Passkey: '.$event->passkey->name);
        }
    }
}
