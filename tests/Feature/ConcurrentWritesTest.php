<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Several processes that read a number and write the next one: what the
 * runners of the pipelines do when they take a job from the queue.
 */
class ConcurrentWritesTest extends TestCase
{
    public function test_transactions_that_read_and_then_write_wait_for_each_other(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'hub-db-');
        config(['database.connections.shared' => ['database' => $file] + config('database.connections.sqlite')]);
        DB::connection('shared')->statement('create table counters (id integer primary key autoincrement, value integer)');
        DB::connection('shared')->table('counters')->insert(['value' => 0]);

        $code = <<<'PHP'
            for ($i = 0; $i < 40; $i++) {
                DB::transaction(function () {
                    $value = DB::table('counters')->value('value');
                    usleep(500);
                    DB::table('counters')->update(['value' => $value + 1]);
                });
            }
            PHP;
        $processes = array_map(function () use ($file, $code) {
            $process = new Process([(new PhpExecutableFinder)->find(false), base_path('artisan'), 'tinker', '--execute='.$code], base_path(), ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $file, 'APP_ENV' => 'local']);
            $process->start();

            return $process;
        }, range(1, 4));

        foreach ($processes as $process) {
            $process->wait();
            $this->assertStringNotContainsString('locked', $process->getOutput().$process->getErrorOutput());
        }

        $this->assertSame(160, DB::connection('shared')->table('counters')->value('value'));
        @unlink($file);
    }
}
