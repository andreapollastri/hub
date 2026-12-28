<?php

namespace App\Console\Commands;

use App\Jobs\AskServer;
use App\Models\Environment;
use App\Models\Server;
use App\Services\Deployments\Deployer;
use App\Services\Deployments\Environments;
use App\Services\Deployments\Previews;
use Illuminate\Console\Command;

class Deployments extends Command
{
    protected $signature = 'hub:deployments {--ask : Ask every server what is live, also when nothing was left behind}';

    protected $description = 'Go on with the releases a restart left behind, and follow the applications that are being created. The worker runs it every minute';

    public function handle(Deployer $deployer, Previews $previews, Environments $environments): int
    {
        $deployer->pickUp();
        $previews->pickUp();

        Environment::with('repository.project')->whereNotNull('app_job')->get()->each(fn (Environment $environment) => $environments->followApp($environment));

        if ($this->option('ask')) {
            Server::pluck('id')->each(fn (int $id) => AskServer::dispatch($id));
        }

        return self::SUCCESS;
    }
}
