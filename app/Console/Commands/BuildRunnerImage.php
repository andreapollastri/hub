<?php

namespace App\Console\Commands;

use App\Services\Pipelines\Executors\DockerExecutor;
use App\Services\Pipelines\Executors\ExecutorException;
use Illuminate\Console\Command;

class BuildRunnerImage extends Command
{
    protected $signature = 'hub:runner-image
        {php?* : The PHP versions to build, for example 8.4. Without one, the default version}
        {--all : Every version a .hub.yml may ask for}';

    protected $description = 'Build the Docker image pipeline jobs run in, from runner/Dockerfile';

    public function handle(DockerExecutor $docker): int
    {
        $allowed = (array) config('hub.pipelines.php_versions');
        $versions = $this->option('all') ? $allowed : ($this->argument('php') ?: [(string) config('hub.pipelines.default_php')]);

        foreach ($versions as $php) {
            if (! in_array($php, $allowed, true)) {
                $this->error('PHP '.$php.' is not one of '.implode(', ', $allowed).'.');

                return self::FAILURE;
            }
        }

        foreach ($versions as $php) {
            $this->info('Building the image for PHP '.$php.'…');

            try {
                $docker->build($php, fn (string $output) => $this->output->write($output));
            } catch (ExecutorException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->info('PHP '.$php.' is ready.');
        }

        return self::SUCCESS;
    }
}
