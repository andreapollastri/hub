<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The shell side of Hub, tested by scripts of its own in tests/installer.
 */
class InstallerTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function scripts(): array
    {
        $scripts = glob(dirname(__DIR__).'/installer/*.test.sh');

        return array_combine(array_map(fn (string $path) => basename($path, '.test.sh'), $scripts), array_map(fn (string $path) => [$path], $scripts));
    }

    #[DataProvider('scripts')]
    public function test_the_scripts_of_the_server(string $script): void
    {
        foreach (['bash', 'git', 'flock', 'tar', 'timeout'] as $program) {
            if (PHP_OS_FAMILY !== 'Linux' || (new ExecutableFinder)->find($program) === null) {
                $this->markTestSkipped('This test needs Linux with bash, git, flock and tar.');
            }
        }

        // Without the settings PHPUnit gives to the application
        $process = new Process(['bash', $script], env: array_fill_keys(array_keys($_ENV + $_SERVER), false) + ['PATH' => getenv('PATH'), 'HOME' => sys_get_temp_dir()], timeout: 300);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
    }
}
