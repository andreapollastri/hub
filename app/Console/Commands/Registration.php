<?php

namespace App\Console\Commands;

use App\Enums\AuditAction;
use App\Services\Audit\AuditLog;
use App\Services\People\PeopleSettings;
use Illuminate\Console\Command;

class Registration extends Command
{
    protected $signature = 'hub:registration {state? : open or closed. Says which it is when omitted}';

    protected $description = 'Whether anyone who reaches the sign-in page can create an account';

    public function handle(AuditLog $audit): int
    {
        $state = $this->argument('state');

        if ($state !== null && ! in_array($state, ['open', 'closed'], true)) {
            $this->error('Write open or closed.');

            return self::FAILURE;
        }

        if ($state !== null) {
            PeopleSettings::change(['registration' => $state === 'open']);
            $audit->record(AuditAction::PeopleRulesChanged, subject: 'Registration '.$state);
        }

        $this->line(PeopleSettings::current()->registration ? 'open' : 'closed');

        return self::SUCCESS;
    }
}
