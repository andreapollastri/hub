<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\File;

abstract class TestCase extends BaseTestCase
{
    private string $repositoriesPath;

    protected function setUp(): void
    {
        parent::setUp();

        // Pages render without a built front end.
        $this->withoutVite();

        // Each test gets its own empty directory for bare repositories.
        $this->repositoriesPath = sys_get_temp_dir().'/hub-tests-'.bin2hex(random_bytes(8));
        config(['hub.repositories_path' => $this->repositoriesPath]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->repositoriesPath);

        parent::tearDown();
    }
}
