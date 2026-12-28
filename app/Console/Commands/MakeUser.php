<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesPassword;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

class MakeUser extends Command
{
    use ResolvesPassword;

    protected $signature = 'hub:make-user
        {--name= : The name shown to the team}
        {--email= : The address used to sign in}
        {--password-stdin : Read the password from standard input}';

    protected $description = 'Create an account, for a server where registration is closed';

    public function handle(): int
    {
        $name = $this->option('name') ?: ($this->input->isInteractive() ? $this->ask('Name') : null);
        $email = $this->option('email') ?: ($this->input->isInteractive() ? $this->ask('Email') : null);

        $validator = Validator::make(
            ['name' => $name, 'email' => $email],
            ['name' => 'required|string|max:255', 'email' => 'required|string|lowercase|email|max:255|unique:'.User::class],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $resolved = $this->resolvePassword();

        if ($resolved === null) {
            return self::FAILURE;
        }

        [$password, $generated] = $resolved;

        User::create(['name' => $name, 'email' => $email, 'password' => $password]);

        $this->info("Account created for {$email}.");

        if ($generated) {
            $this->line("Password: {$password}");
        }

        return self::SUCCESS;
    }
}
