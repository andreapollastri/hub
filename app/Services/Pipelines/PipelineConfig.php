<?php

namespace App\Services\Pipelines;

use App\Models\Secret;
use Cron\CronExpression;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * A .hub.yml, read and checked.
 *
 *     php: [8.3, 8.4]
 *     services: [mariadb, redis]
 *     secrets: [STRIPE_KEY]
 *     env:
 *       APP_ENV: testing
 *
 *     stages:
 *       build:
 *         - composer
 *         - npm: build
 *       test:
 *         - pest: { parallel: true, min_coverage: 80 }
 *       quality:
 *         - phpstan: { level: 8 }
 *         - pint
 *       security:
 *         - composer-audit
 *         - run: php artisan about
 *
 *     schedule: 0 3 * * *
 *     artifacts:
 *       coverage: [coverage/, clover.xml]
 *
 * The format is Hub's own. A stage is a list of steps; a step is one of the
 * names below, alone or with its options, and becomes one command. Nothing
 * of the file reaches a shell except through that table: options are checked
 * one by one, and only `run` carries a command written by the author.
 */
final class PipelineConfig
{
    public const MAX_BYTES = 64 * 1024;

    private const KEYS = ['php', 'services', 'secrets', 'env', 'stages', 'schedule', 'artifacts', 'deploy'];

    private const STEPS = ['composer', 'npm', 'pest', 'phpunit', 'phpstan', 'pint', 'composer-audit', 'checkpoint', 'run'];

    private const DATABASES = ['mariadb', 'mysql', 'postgres'];

    private const DEPLOY_KEYS = ['on', 'target', 'approval', 'health', 'smoke', 'rollback', 'env'];

    /**
     * @param  list<string>  $php
     * @param  list<string>  $services
     * @param  list<string>  $secrets
     * @param  array<string, string>  $env
     * @param  array<string, list<array{name: string, command: string, report?: string}>>  $stages
     * @param  list<array{cron: string, timezone: string, branch: string|null}>  $schedule
     * @param  array<string, array{paths: list<string>, days: int}>  $artifacts
     * @param  array<string, array<string, mixed>>  $deploy
     */
    private function __construct(
        public readonly array $php,
        public readonly array $services,
        public readonly array $secrets,
        public readonly array $env,
        public readonly array $stages,
        public readonly array $schedule,
        public readonly array $artifacts,
        public readonly array $deploy,
    ) {}

    /**
     * @throws PipelineConfigException
     */
    public static function parse(string $yaml): self
    {
        if (strlen($yaml) > self::MAX_BYTES) {
            throw new PipelineConfigException(['The file is larger than '.(self::MAX_BYTES / 1024).' KB.']);
        }

        try {
            $data = Yaml::parse($yaml);
        } catch (ParseException $e) {
            throw new PipelineConfigException(['This is not valid YAML: '.$e->getMessage()]);
        }

        if (! is_array($data) || $data === [] || array_is_list($data)) {
            throw new PipelineConfigException(['The file must be a list of keys, starting with "stages:".']);
        }

        $problems = [];

        foreach (array_keys($data) as $key) {
            if (! in_array($key, self::KEYS, true)) {
                $problems[] = 'Unknown key "'.$key.'". The keys are: '.implode(', ', self::KEYS).'.';
            }
        }

        $config = new self(
            self::php($data['php'] ?? null, $problems),
            self::services($data['services'] ?? [], $problems),
            self::secrets($data['secrets'] ?? [], $problems),
            self::env($data['env'] ?? [], $problems),
            self::stages($data['stages'] ?? null, $problems),
            self::schedule($data['schedule'] ?? [], $problems),
            self::artifacts($data['artifacts'] ?? [], $problems),
            self::deploy($data['deploy'] ?? [], $problems),
        );

        if ($problems !== []) {
            throw new PipelineConfigException($problems);
        }

        return $config;
    }

    /**
     * @param  array<string, mixed>  $data  what toArray() returned
     */
    public static function fromArray(array $data): self
    {
        return new self($data['php'], $data['services'], $data['secrets'], $data['env'], $data['stages'], $data['schedule'] ?? [], $data['artifacts'] ?? [], $data['deploy'] ?? []);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'php' => $this->php,
            'services' => $this->services,
            'secrets' => $this->secrets,
            'env' => $this->env,
            'stages' => $this->stages,
            'schedule' => $this->schedule,
            'artifacts' => $this->artifacts,
            'deploy' => $this->deploy,
        ];
    }

    /**
     * @param  list<string>  $problems
     * @return list<string>
     */
    private static function php(mixed $value, array &$problems): array
    {
        $allowed = (array) config('hub.pipelines.php_versions');

        if ($value === null) {
            return [(string) config('hub.pipelines.default_php')];
        }

        $versions = [];

        foreach (is_array($value) ? $value : [$value] as $version) {
            // YAML reads 8.4 as a number.
            $version = is_float($version) ? number_format($version, 1, '.', '') : (is_string($version) ? trim($version) : $version);

            if (! is_string($version) || ! in_array($version, $allowed, true)) {
                $problems[] = 'php: '.self::show($version).' is not a version this server runs. Use '.implode(', ', $allowed).', written with its minor version.';

                continue;
            }

            $versions[$version] = true;
        }

        if ($versions === [] && $problems === []) {
            $problems[] = 'php: name at least one version, or leave the key out.';
        }

        return array_map('strval', array_keys($versions));
    }

    /**
     * @param  list<string>  $problems
     * @return list<string>
     */
    private static function services(mixed $value, array &$problems): array
    {
        $known = array_keys((array) config('hub.pipelines.services'));
        $services = [];

        if (! is_array($value) || ! array_is_list($value)) {
            $problems[] = 'services: write a list, for example [mariadb, redis].';

            return [];
        }

        foreach ($value as $service) {
            if (! is_string($service) || ! in_array($service, $known, true)) {
                $problems[] = 'services: '.self::show($service).' is not a service. The services are: '.implode(', ', $known).'.';

                continue;
            }

            $services[$service] = true;
        }

        if (count(array_intersect(array_keys($services), self::DATABASES)) > 1) {
            $problems[] = 'services: choose one database among '.implode(', ', self::DATABASES).'. A job gets one set of DB_* variables.';
        }

        return array_keys($services);
    }

    /**
     * @param  list<string>  $problems
     * @return list<string>
     */
    private static function secrets(mixed $value, array &$problems): array
    {
        $secrets = [];

        if (! is_array($value) || ! array_is_list($value)) {
            $problems[] = 'secrets: write a list of names, for example [STRIPE_KEY].';

            return [];
        }

        foreach ($value as $name) {
            if (! is_string($name) || preg_match(Secret::NAME_PATTERN, $name) !== 1 || Secret::isReservedName($name)) {
                $problems[] = 'secrets: '.self::show($name).' cannot be the name of a secret. Use capital letters, digits and underscores, starting with a letter.';

                continue;
            }

            $secrets[$name] = true;
        }

        return array_keys($secrets);
    }

    /**
     * @param  list<string>  $problems
     * @return array<string, string>
     */
    private static function env(mixed $value, array &$problems): array
    {
        $env = [];

        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $problems[] = 'env: write names and values, one per line.';

            return [];
        }

        foreach ($value as $name => $item) {
            if (! is_string($name) || preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $name) !== 1 || Secret::isReservedName($name)) {
                $problems[] = 'env: '.self::show($name).' cannot be the name of a variable.';

                continue;
            }

            if (is_bool($item)) {
                $item = $item ? 'true' : 'false';
            }

            if ($item !== null && ! is_scalar($item)) {
                $problems[] = 'env: the value of '.$name.' must be one line of text.';

                continue;
            }

            $env[$name] = (string) $item;
        }

        return $env;
    }

    /**
     * @param  list<string>  $problems
     * @return array<string, list<array{name: string, command: string}>>
     */
    private static function stages(mixed $value, array &$problems): array
    {
        if (! is_array($value) || $value === [] || array_is_list($value)) {
            $problems[] = 'stages: name at least one stage, each with its list of steps.';

            return [];
        }

        if (count($value) > 12) {
            $problems[] = 'stages: a pipeline has 12 stages at most.';
        }

        $stages = [];

        foreach ($value as $stage => $steps) {
            $stage = (string) $stage;

            if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $stage) !== 1) {
                $problems[] = 'stages: '.self::show($stage).' cannot be the name of a stage. Use lowercase letters, digits and dashes.';

                continue;
            }

            if (! is_array($steps) || $steps === [] || ! array_is_list($steps)) {
                $problems[] = 'stages.'.$stage.': write a list of steps, each on a line that starts with a dash.';

                continue;
            }

            if (count($steps) > 20) {
                $problems[] = 'stages.'.$stage.': a stage has 20 steps at most.';
            }

            $stages[$stage] = [];

            foreach ($steps as $index => $step) {
                $where = 'stages.'.$stage.', step '.($index + 1);
                $before = count($problems);
                $built = self::step($step, $where, $problems);

                if ($built !== null && count($problems) === $before) {
                    $stages[$stage][] = $built;
                }
            }
        }

        return $stages;
    }

    /**
     * One step: a name alone ("composer"), or a name with its options
     * ("npm: build", "pest: { parallel: true }").
     *
     * @param  list<string>  $problems
     * @return array{name: string, command: string, report?: string}|null
     */
    private static function step(mixed $step, string $where, array &$problems): ?array
    {
        if (is_string($step)) {
            [$name, $options] = [$step, null];
        } elseif (is_array($step) && count($step) === 1 && is_string(array_key_first($step))) {
            [$name, $options] = [array_key_first($step), reset($step)];
        } else {
            $problems[] = $where.': write the name of a step, alone or followed by a colon and its options.';

            return null;
        }

        if (! in_array($name, self::STEPS, true)) {
            $problems[] = $where.': '.self::show($name).' is not a step. The steps are: '.implode(', ', self::STEPS).'.';

            return null;
        }

        $fail = function (string $message) use ($where, $name, &$problems): void {
            $problems[] = $where.' ('.$name.'): '.$message;
        };

        return match ($name) {
            'composer' => self::composer($options, $fail),
            'npm' => self::npm($options, $fail),
            'pest' => self::pest($options, $fail),
            'phpunit' => self::phpunit($options, $fail),
            'phpstan' => self::phpstan($options, $fail),
            'pint' => self::plain('pint', 'vendor/bin/pint --test', $options, $fail)
                + ['report' => 'vendor/bin/pint --test --format=checkstyle > "$HUB_REPORTS/pint.xml"'],
            'composer-audit' => self::composerAudit($options, $fail),
            'checkpoint' => self::checkpoint($options, $fail),
            'run' => self::run($options, $fail),
        };
    }

    /**
     * @param  callable(string): void  $fail
     * @return array{name: string, command: string}
     */
    private static function composer(mixed $options, callable $fail): array
    {
        $options = self::options($options, ['dev' => 'bool', 'scripts' => 'bool'], $fail);
        $command = 'composer install --no-interaction --no-progress --prefer-dist';

        if (($options['dev'] ?? true) === false) {
            $command .= ' --no-dev';
        }

        if (($options['scripts'] ?? true) === false) {
            $command .= ' --no-scripts';
        }

        return ['name' => 'composer', 'command' => $command];
    }

    /**
     * "npm" installs; "npm: build" or "npm: [lint, build]" also runs those scripts.
     *
     * @param  callable(string): void  $fail
     * @return array{name: string, command: string}
     */
    private static function npm(mixed $options, callable $fail): array
    {
        $scripts = $options === null ? [] : (is_array($options) && array_is_list($options) ? $options : [$options]);
        $command = 'npm ci --no-audit --no-fund';

        foreach ($scripts as $script) {
            if (! is_string($script) || preg_match('/^[A-Za-z0-9][A-Za-z0-9:_.-]{0,63}$/', $script) !== 1) {
                $fail('write the name of a script of package.json, or a list of names.');

                continue;
            }

            $command .= ' && npm run '.$script;
        }

        return ['name' => trim('npm '.implode(' ', array_filter($scripts, 'is_string'))), 'command' => $command];
    }

    /**
     * @param  callable(string): void  $fail
     * @return array{name: string, command: string}
     */
    private static function pest(mixed $options, callable $fail): array
    {
        $options = self::options($options, ['parallel' => 'bool', 'min_coverage' => 'percent'], $fail);
        $command = 'vendor/bin/pest --log-junit="$HUB_REPORTS/pest.xml"';

        if ($options['parallel'] ?? false) {
            $command .= ' --parallel';
        }

        if (isset($options['min_coverage'])) {
            $command .= ' --coverage --min='.$options['min_coverage'];
        }

        return ['name' => 'pest', 'command' => $command];
    }

    /**
     * @param  callable(string): void  $fail
     * @return array{name: string, command: string}
     */
    private static function phpunit(mixed $options, callable $fail): array
    {
        $options = self::options($options, ['testsuite' => 'word'], $fail);
        $command = 'vendor/bin/phpunit --log-junit="$HUB_REPORTS/phpunit.xml"';

        if (isset($options['testsuite'])) {
            $command .= ' --testsuite='.$options['testsuite'];
        }

        return ['name' => 'phpunit', 'command' => $command];
    }

    /**
     * @param  callable(string): void  $fail
     * @return array{name: string, command: string, report: string}
     */
    private static function phpstan(mixed $options, callable $fail): array
    {
        $options = self::options($options, ['level' => 'level', 'memory' => 'memory'], $fail);
        $command = 'vendor/bin/phpstan analyse --no-progress --memory-limit='.($options['memory'] ?? '1G');

        if (isset($options['level'])) {
            $command .= ' --level='.$options['level'];
        }

        // PHPStan writes one format at a time. The second time it reads its cache, and takes a moment.
        return ['name' => 'phpstan', 'command' => $command, 'report' => $command.' --error-format=checkstyle > "$HUB_REPORTS/phpstan.xml"'];
    }

    /**
     * @param  callable(string): void  $fail
     * @return array{name: string, command: string}
     */
    private static function composerAudit(mixed $options, callable $fail): array
    {
        $options = self::options($options, ['dev' => 'bool'], $fail);

        return ['name' => 'composer-audit', 'command' => 'composer audit --no-interaction'.(($options['dev'] ?? true) === false ? ' --no-dev' : '')];
    }

    /**
     * Checkpoint, the security scanner for Laravel applications: the project
     * must require andreapollastri/checkpoint.
     *
     * @param  callable(string): void  $fail
     * @return array{name: string, command: string}
     */
    private static function checkpoint(mixed $options, callable $fail): array
    {
        $options = self::options($options, ['fail_on' => 'fail_on', 'only' => 'words', 'skip' => 'words'], $fail);
        $command = 'php artisan checkpoint:scan';

        foreach (['only', 'skip'] as $list) {
            if (isset($options[$list])) {
                $command .= ' --'.$list.'='.implode(',', $options[$list]);
            }
        }

        if (($options['fail_on'] ?? 'failure') === 'warning') {
            $command .= ' --fail-on-warn';
        }

        return ['name' => 'checkpoint', 'command' => $command];
    }

    /**
     * A command of the author: "run: php artisan about", or with a name of
     * its own, "run: { name: Lint Blade, command: ... }".
     *
     * @param  callable(string): void  $fail
     * @return array{name: string, command: string}
     */
    private static function run(mixed $options, callable $fail): array
    {
        $name = 'run';
        $command = $options;

        if (is_array($options)) {
            $unknown = array_diff(array_keys($options), ['name', 'command']);
            $command = $options['command'] ?? null;
            $name = $options['name'] ?? 'run';

            if ($unknown !== [] || ! is_string($name) || preg_match('/^[\w .:()\/-]{1,60}$/u', $name) !== 1) {
                $fail('write "run: <command>", or "run: { name: <a short name>, command: <command> }".');
            }
        }

        if (! is_string($command) || trim($command) === '' || strlen($command) > 4000 || str_contains($command, "\0")) {
            $fail('write the command to run, 4000 characters at most.');

            return ['name' => 'run', 'command' => ''];
        }

        return ['name' => (string) $name, 'command' => trim($command)];
    }

    /**
     * A step that takes no option.
     *
     * @param  callable(string): void  $fail
     * @return array{name: string, command: string}
     */
    private static function plain(string $name, string $command, mixed $options, callable $fail): array
    {
        self::options($options, [], $fail);

        return ['name' => $name, 'command' => $command];
    }

    /**
     * The options of a step, each checked against its type. Only values that
     * passed the check are returned, so they are safe inside a command.
     *
     * @param  array<string, string>  $types
     * @param  callable(string): void  $fail
     * @return array<string, mixed>
     */
    private static function options(mixed $options, array $types, callable $fail): array
    {
        if ($options === null) {
            return [];
        }

        if (! is_array($options) || ($options !== [] && array_is_list($options))) {
            $fail($types === [] ? 'this step takes no options.' : 'write its options between braces: { '.implode(', ', array_map(fn (string $key) => $key.': …', array_keys($types))).' }.');

            return [];
        }

        $checked = [];

        foreach ($options as $key => $value) {
            if (! isset($types[$key])) {
                $fail($types === [] ? 'this step takes no options.' : 'unknown option '.self::show($key).'. Its options are: '.implode(', ', array_keys($types)).'.');

                continue;
            }

            $valid = match ($types[$key]) {
                'bool' => is_bool($value),
                'percent' => is_int($value) && $value >= 0 && $value <= 100,
                'word' => is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $value) === 1,
                'words' => is_array($value) && $value !== [] && array_is_list($value) && array_filter($value, fn ($word) => ! is_string($word) || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $word) !== 1) === [],
                'level' => (is_int($value) && $value >= 0 && $value <= 10) || $value === 'max',
                'memory' => is_string($value) && preg_match('/^[1-9][0-9]{0,4}[MG]$/', $value) === 1,
                'fail_on' => in_array($value, ['failure', 'warning'], true),
            };

            if (! $valid) {
                $fail(match ($types[$key]) {
                    'bool' => $key.' is true or false.',
                    'percent' => $key.' is a whole number from 0 to 100.',
                    'word' => $key.' is one word: letters, digits, dashes and underscores.',
                    'words' => $key.' is a list of words: letters, digits, dashes and underscores.',
                    'level' => $key.' is a number from 0 to 10, or max.',
                    'memory' => $key.' is a size such as 512M or 2G.',
                    'fail_on' => $key.' is failure or warning.',
                });

                continue;
            }

            $checked[$key] = $value;
        }

        return $checked;
    }

    /**
     * When the pipeline runs by itself: "0 3 * * *", or a list, each a line
     * of cron alone or with its branch and its time zone.
     *
     * @param  list<string>  $problems
     * @return list<array{cron: string, timezone: string, branch: string|null}>
     */
    private static function schedule(mixed $value, array &$problems): array
    {
        $schedule = [];
        $items = is_array($value) && array_is_list($value) ? $value : [$value];

        if (count($items) > 10) {
            $problems[] = 'schedule: a pipeline has 10 times at most.';
        }

        foreach ($items as $item) {
            $item = is_array($item) ? $item : ['cron' => $item];
            $cron = is_string($item['cron'] ?? null) ? (string) preg_replace('/\s+/', ' ', trim($item['cron'])) : '';
            $timezone = $item['timezone'] ?? (string) config('app.timezone');
            $branch = $item['branch'] ?? null;

            if (array_diff(array_keys($item), ['cron', 'branch', 'timezone']) !== []) {
                $problems[] = 'schedule: write a line of cron, or { cron: "0 3 * * *", branch: main, timezone: Europe/Rome }.';
            } elseif (count(explode(' ', $cron)) !== 5 || ! CronExpression::isValidExpression($cron)) {
                $problems[] = 'schedule: '.self::show($item['cron'] ?? $value).' is not a time. Write the five fields of cron: "0 3 * * *" is every day at three.';
            } elseif (! is_string($timezone) || ! in_array($timezone, timezone_identifiers_list(), true)) {
                $problems[] = 'schedule: '.self::show($timezone).' is not a time zone. Write one such as Europe/Rome.';
            } elseif ($branch !== null && (! is_string($branch) || $branch === '' || strlen($branch) > 200)) {
                $problems[] = 'schedule: branch is the name of a branch.';
            } elseif (self::tooOften($cron)) {
                $problems[] = 'schedule: '.self::show($cron).' runs too often. Leave ten minutes at least between two runs.';
            } else {
                $schedule[] = ['cron' => $cron, 'timezone' => $timezone, 'branch' => $branch];
            }
        }

        return $schedule;
    }

    private static function tooOften(string $cron): bool
    {
        $dates = (new CronExpression($cron))->getMultipleRunDates(12, '2026-01-01 00:00:00');

        foreach (array_slice($dates, 1) as $i => $date) {
            if ($date->getTimestamp() - $dates[$i]->getTimestamp() < 600) {
                return true;
            }
        }

        return false;
    }

    /**
     * What stays to be downloaded when the run is over: "app: dist/app.zip",
     * a list of paths, or the paths with the days they are kept.
     *
     * @param  list<string>  $problems
     * @return array<string, array{paths: list<string>, days: int}>
     */
    private static function artifacts(mixed $value, array &$problems): array
    {
        $most = (int) config('hub.pipelines.artifact_days_max');
        $artifacts = [];

        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $problems[] = 'artifacts: give each one a name, for example "coverage: coverage/".';

            return [];
        }

        if (count($value) > 20) {
            $problems[] = 'artifacts: a pipeline leaves 20 at most.';
        }

        foreach ($value as $name => $item) {
            $where = 'artifacts.'.$name;
            $item = is_array($item) && ! array_is_list($item) ? $item : ['paths' => $item];
            $paths = is_array($item['paths'] ?? null) ? $item['paths'] : [$item['paths'] ?? null];
            $days = $item['days'] ?? min($most, (int) config('hub.pipelines.artifact_days'));

            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', (string) $name) !== 1) {
                $problems[] = 'artifacts: '.self::show($name).' cannot be the name of one. Use letters, digits, dots and dashes.';
            } elseif (array_diff(array_keys($item), ['paths', 'days']) !== [] || $paths === [] || count($paths) > 50) {
                $problems[] = $where.': write a path, a list of paths, or { paths: [coverage/], days: 7 }.';
            } elseif (! is_int($days) || $days < 1 || $days > $most) {
                $problems[] = $where.': days is a number from 1 to '.$most.'.';
            } else {
                // They end up in a command of the shell, which reads the * and the ?
                $wrong = array_filter($paths, fn ($path) => ! is_string($path) || preg_match('#^[A-Za-z0-9._*?@+/-]{1,200}$#', $path) !== 1 || in_array($path[0], ['/', '-'], true) || in_array('..', explode('/', $path), true));

                foreach ($wrong as $path) {
                    $problems[] = $where.': '.self::show($path).' is not a path of the repository. It starts without a slash, and * stands for any name.';
                }

                $artifacts[(string) $name] = ['paths' => array_values($paths), 'days' => $days];
            }
        }

        return $artifacts;
    }

    /**
     * The deploy section is read and checked, and nothing is deployed yet:
     * deployments through Cipi are not built.
     *
     * @param  list<string>  $problems
     * @return array<string, array<string, mixed>>
     */
    private static function deploy(mixed $value, array &$problems): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $problems[] = 'deploy: name the environments, each with its target.';

            return [];
        }

        $deploy = [];

        foreach ($value as $environment => $settings) {
            $environment = (string) $environment;

            if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $environment) !== 1 || ! is_array($settings) || array_is_list($settings)) {
                $problems[] = 'deploy: '.self::show($environment).' must be an environment with its settings, such as "target: cipi://server/app".';

                continue;
            }

            foreach (array_keys($settings) as $key) {
                if (! in_array($key, self::DEPLOY_KEYS, true)) {
                    $problems[] = 'deploy.'.$environment.': unknown key '.self::show($key).'. The keys are: '.implode(', ', self::DEPLOY_KEYS).'.';
                }
            }

            if (! is_string($settings['target'] ?? null) || preg_match('~^cipi://[A-Za-z0-9._-]+/[A-Za-z0-9._-]+$~', $settings['target']) !== 1) {
                $problems[] = 'deploy.'.$environment.': the target is written cipi://<server>/<app>.';
            }

            $deploy[$environment] = $settings;
        }

        return $deploy;
    }

    private static function show(mixed $value): string
    {
        return is_scalar($value) ? '"'.mb_strimwidth((string) (is_bool($value) ? ($value ? 'true' : 'false') : $value), 0, 40, '…').'"' : 'this value';
    }
}
