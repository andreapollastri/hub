<?php

namespace App\Console\Commands;

use App\Jobs\CallWebhooks;
use App\Services\Server\Supervisor;
use Illuminate\Console\Command;

class Worker extends Command
{
    protected $signature = 'hub:worker';

    protected $description = 'Do what nobody should wait for: webhooks, mail, and what runs by the clock. The hub-worker service starts this';

    public function handle(Supervisor $supervisor): int
    {
        $supervisor->run([
            ['queue:work', '--queue='.CallWebhooks::QUEUE.',default', '--tries=3', '--backoff=60', '--timeout=900', '--sleep=1', '--max-time=3600'],
            ['schedule:work'],
        ], fn (string $text) => $this->line($text));

        return self::SUCCESS;
    }
}
