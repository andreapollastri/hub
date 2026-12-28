<?php

namespace App\Console\Commands;

use App\Models\SshKey;
use App\Services\Ssh\SshAccess;
use Illuminate\Console\Command;

/**
 * sshd asks it about every key somebody signs in with (AuthorizedKeysCommand):
 * a line for a key Hub knows, nothing for the others.
 */
class SshKeys extends Command
{
    protected $signature = 'hub:ssh-keys {type : the type of the key} {key : the key, in base64}';

    protected $description = 'Tell sshd whether a public key belongs to somebody';

    protected $hidden = true;

    public function handle(): int
    {
        $key = SshAccess::enabled() ? SshKey::findByKey((string) $this->argument('type'), (string) $this->argument('key')) : null;

        if ($key !== null) {
            $this->line($key->authorizedKey());
        }

        return self::SUCCESS;
    }
}
