<?php

namespace App\Console\Commands\Concerns;

use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * The password of a command that creates or changes an account: read from standard input
 * (so it never shows in the process list), typed at a prompt, or generated.
 */
trait ResolvesPassword
{
    /**
     * Returns the password and whether it was generated, or null (after saying why) when it is not acceptable.
     *
     * @return array{0: string, 1: bool}|null
     */
    protected function resolvePassword(): ?array
    {
        $generated = false;

        if ($this->option('password-stdin')) {
            $password = rtrim((string) stream_get_contents(STDIN), "\r\n");
        } elseif ($this->input->isInteractive()) {
            $password = (string) $this->secret('Password (leave empty to generate one)');

            if ($password !== '' && $password !== (string) $this->secret('Again')) {
                $this->error('The two passwords differ.');

                return null;
            }
        } else {
            $this->error('Give the password on standard input with --password-stdin.');

            return null;
        }

        if ($password === '') {
            $password = Str::password(20, symbols: false);
            $generated = true;
        }

        $validator = Validator::make(['password' => $password], ['password' => [Password::defaults()]]);

        if ($validator->fails()) {
            $this->error($validator->errors()->first('password'));

            return null;
        }

        return [$password, $generated];
    }
}
