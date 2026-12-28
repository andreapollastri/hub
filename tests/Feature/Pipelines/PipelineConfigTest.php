<?php

namespace Tests\Feature\Pipelines;

use App\Services\Pipelines\PipelineConfig;
use App\Services\Pipelines\PipelineConfigException;
use Tests\TestCase;

class PipelineConfigTest extends TestCase
{
    /**
     * @return list<string>
     */
    private function problems(string $yaml): array
    {
        try {
            PipelineConfig::parse($yaml);
        } catch (PipelineConfigException $e) {
            return $e->problems;
        }

        $this->fail('The file was accepted.');
    }

    public function test_a_full_file_becomes_stages_of_commands(): void
    {
        $config = PipelineConfig::parse(<<<'YAML'
            php: [8.3, 8.4]
            services: [mariadb, redis]
            secrets: [STRIPE_KEY, SENTRY_DSN]
            env:
              APP_ENV: testing
              CACHE: false

            stages:
              build:
                - composer
                - npm: build
              test:
                - pest: { parallel: true, min_coverage: 80 }
                - phpunit: { testsuite: Unit }
              quality:
                - phpstan: { level: 8 }
                - pint
              security:
                - checkpoint: { fail_on: warning, skip: [npm-audit] }
                - composer-audit
                - run: php artisan about
                - run: { name: Lint Blade, command: "php artisan view:cache" }

            deploy:
              production:
                target: cipi://prod-01/shop-api
                approval: required
            YAML);

        $this->assertSame(['8.3', '8.4'], $config->php);
        $this->assertSame(['mariadb', 'redis'], $config->services);
        $this->assertSame(['STRIPE_KEY', 'SENTRY_DSN'], $config->secrets);
        $this->assertSame(['APP_ENV' => 'testing', 'CACHE' => 'false'], $config->env);
        $this->assertSame(['build', 'test', 'quality', 'security'], array_keys($config->stages));
        $this->assertSame(['production'], array_keys($config->deploy));

        $commands = fn (string $stage) => array_column($config->stages[$stage], 'command', 'name');

        $this->assertSame([
            'composer' => 'composer install --no-interaction --no-progress --prefer-dist',
            'npm build' => 'npm ci --no-audit --no-fund && npm run build',
        ], $commands('build'));
        $this->assertSame([
            'pest' => 'vendor/bin/pest --log-junit="$HUB_REPORTS/pest.xml" --parallel --coverage --min=80',
            'phpunit' => 'vendor/bin/phpunit --log-junit="$HUB_REPORTS/phpunit.xml" --testsuite=Unit',
        ], $commands('test'));
        $this->assertSame([
            'phpstan' => 'vendor/bin/phpstan analyse --no-progress --memory-limit=1G --level=8',
            'pint' => 'vendor/bin/pint --test',
        ], $commands('quality'));
        $this->assertSame([
            'checkpoint' => 'php artisan checkpoint:scan --skip=npm-audit --fail-on-warn',
            'composer-audit' => 'composer audit --no-interaction',
            'run' => 'php artisan about',
            'Lint Blade' => 'php artisan view:cache',
        ], $commands('security'));
    }

    public function test_the_smallest_file_gets_the_default_php(): void
    {
        $config = PipelineConfig::parse("stages:\n  test:\n    - phpunit\n");

        $this->assertSame([config('hub.pipelines.default_php')], $config->php);
        $this->assertSame([], $config->services);
        $this->assertSame([], $config->deploy);
    }

    public function test_it_survives_being_stored(): void
    {
        $config = PipelineConfig::parse("php: 8.4\nstages:\n  test:\n    - composer: { dev: false, scripts: false }\n");

        $this->assertEquals($config, PipelineConfig::fromArray(json_decode(json_encode($config->toArray()), true)));
        $this->assertSame('composer install --no-interaction --no-progress --prefer-dist --no-dev --no-scripts', $config->stages['test'][0]['command']);
    }

    public function test_what_is_not_yaml_is_refused(): void
    {
        $this->assertStringContainsString('not valid YAML', $this->problems("stages:\n  test: [\n")[0]);
        $this->assertStringContainsString('list of keys', $this->problems('just words')[0]);
        $this->assertStringContainsString('larger than', $this->problems(str_repeat('a', PipelineConfig::MAX_BYTES + 1))[0]);
    }

    public function test_every_problem_is_reported_at_once(): void
    {
        $problems = $this->problems(<<<'YAML'
            php: [8.4, 7.4]
            services: [mariadb, postgres, oracle]
            secrets: [lower_case, HUB_TOKEN]
            env:
              PATH: /tmp
            jobs: {}
            stages:
              Build:
                - composer
              test:
                - rspec
                - pest: { parallel: yes-please }
                - pint: { fix: true }
                - phpstan: { level: 99 }
                - npm: "build; rm -rf /"
                - run: ""
            deploy:
              production:
                target: ssh://prod
            YAML);

        $text = implode("\n", $problems);

        foreach ([
            'Unknown key "jobs"',
            'php: "7.4" is not a version this server runs',
            '"oracle" is not a service',
            'choose one database',
            'secrets: "lower_case"',
            'secrets: "HUB_TOKEN"',
            'env: "PATH"',
            '"Build" cannot be the name of a stage',
            '"rspec" is not a step',
            'parallel is true or false',
            'this step takes no options',
            'level is a number from 0 to 10, or max',
            'the name of a script of package.json',
            'write the command to run',
            'the target is written cipi://',
        ] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
    }

    public function test_a_file_needs_stages(): void
    {
        $this->assertStringContainsString('name at least one stage', $this->problems("php: 8.4\n")[0]);
        $this->assertStringContainsString('write a list of steps', $this->problems("stages:\n  test: phpunit\n")[0]);
    }

    public function test_a_value_never_reaches_a_command_unchecked(): void
    {
        foreach ([
            '- phpunit: { testsuite: "Unit; id" }',
            '- phpstan: { memory: "1G; id" }',
            '- checkpoint: { only: ["a b"] }',
            '- npm: ["build", "$(id)"]',
            '- run: { name: "x`id`", command: "true" }',
        ] as $step) {
            $this->assertNotSame([], $this->problems("stages:\n  test:\n    ".$step."\n"), $step);
        }
    }
}
