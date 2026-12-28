<?php

namespace Tests\Feature;

use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** The two services of a server start what they should, and stop with it. */
class SupervisorTest extends TestCase
{
    public function test_a_service_starts_its_commands_and_stops_when_asked(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'hub-db-');
        $environment = ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $file, 'QUEUE_CONNECTION' => 'database', 'CACHE_STORE' => 'file', 'APP_ENV' => 'local'];
        $php = (new PhpExecutableFinder)->find(false);
        (new Process([$php, base_path('artisan'), 'migrate', '--force'], base_path(), $environment))->mustRun();

        foreach ([['hub:runner', '--runs=2'], ['hub:worker']] as $command) {
            $service = new Process([$php, base_path('artisan'), ...$command], base_path(), $environment);
            $service->start();
            $children = fn () => count(array_filter(explode("\n", (string) shell_exec('pgrep -P '.$service->getPid()))));

            for ($i = 0; $i < 100 && $children() < 2; $i++) {
                usleep(100_000);
            }
            $this->assertSame(2, $children(), $service->getOutput().$service->getErrorOutput());
            // Time for each one to be ready to hear the signal
            usleep(700_000);

            $service->stop(10);
            $this->assertSame(0, $service->getExitCode(), $service->getErrorOutput());
        }

        @unlink($file);
    }
}
