<?php

namespace App\Services\Deployments;

use App\Models\Secret;
use App\Services\Git\GitRepository;

/**
 * The deploy section of .hub.yml: the environments of a repository, and what
 * has to happen for a commit to reach each of them.
 */
final class DeploySection
{
    private const KEYS = ['on', 'target', 'approval', 'health', 'smoke', 'rollback', 'env', 'database'];

    private const LIMIT = 10;

    /**
     * Read what somebody wrote, and say what is wrong with it.
     *
     * @param  list<string>  $problems
     * @return array<string, array<string, mixed>> by the name of the environment
     */
    public static function read(mixed $value, array &$problems): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $problems[] = 'deploy: name the environments, each with its target.';

            return [];
        }

        if (count($value) > self::LIMIT) {
            $problems[] = 'deploy: a repository has '.self::LIMIT.' environments at most.';

            return [];
        }

        $deploy = [];

        foreach ($value as $name => $settings) {
            $name = (string) $name;

            // Hub names its branches after them, and "pull-12" is the one of a pull request
            if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $name) !== 1 || preg_match('/^pull-\d+$/', $name) === 1 || ! is_array($settings) || array_is_list($settings)) {
                $problems[] = 'deploy: '.self::show($name).' must be an environment with its settings, such as "target: cipi://server/app".';

                continue;
            }

            $deploy[$name] = self::environment('deploy.'.$name, $settings, $problems);
        }

        if (count(array_filter($deploy, fn (array $settings) => $settings['pulls'])) > 1) {
            $problems[] = 'deploy: only one environment can be the one of the pull requests.';
        }

        return $deploy;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  list<string>  $problems
     * @return array<string, mixed>
     */
    private static function environment(string $at, array $settings, array &$problems): array
    {
        foreach (array_keys($settings) as $key) {
            if (! in_array($key, self::KEYS, true)) {
                $problems[] = $at.': unknown key '.self::show($key).'. The keys are: '.implode(', ', self::KEYS).'.';
            }
        }

        if (! is_string($settings['target'] ?? null) || preg_match('~^cipi://([A-Za-z0-9._-]+)/([A-Za-z0-9._-]+)$~', $settings['target'], $target) !== 1) {
            $problems[] = $at.': the target is written cipi://<server>/<app>.';
        }

        $on = self::on($at, $settings['on'] ?? null, $problems);
        $approval = $settings['approval'] ?? false;
        $rollback = $settings['rollback'] ?? 'auto';
        $health = $settings['health'] ?? null;
        $smoke = $settings['smoke'] ?? null;
        $database = $settings['database'] ?? null;

        if (! in_array($approval, ['required', 'none', true, false], true)) {
            $problems[] = $at.': approval is required or none.';
        }

        if (! in_array($rollback, ['auto', 'manual', true, false], true)) {
            $problems[] = $at.': rollback is auto or manual.';
        }

        if ($health === false || $health === 'none') {
            $health = null;
        } elseif ($health !== null && (! is_string($health) || preg_match('~^/[A-Za-z0-9._\~/?=&%-]{0,120}$~', $health) !== 1)) {
            $problems[] = $at.': health is a path of the application, such as /up.';
            $health = null;
        }

        if ($smoke !== null) {
            // Cipi runs Artisan commands, and refuses whatever could be more than one
            $smoke = is_string($smoke) ? preg_replace('/^(php\s+)?artisan\s+/', '', trim($smoke)) : '';

            if (preg_match('~^[A-Za-z0-9:_/.=-]+( +[A-Za-z0-9:_/.=-]+)*$~', $smoke) !== 1 || str_starts_with(strtolower($smoke), 'tinker')) {
                $problems[] = $at.': smoke is one Artisan command without quotes, such as "php artisan app:smoke".';
            }
        }

        if ($database !== null && (! $on['pulls'] || ! in_array($database, ['empty', 'copy', 'none'], true))) {
            $problems[] = $at.': '.($on['pulls'] ? 'database is empty, copy or none.' : 'database is for the environment of the pull requests.');
        }

        return [
            'server' => $target[1] ?? '',
            'app' => $target[2] ?? '',
            ...$on,
            'approval' => in_array($approval, ['required', true], true),
            'health' => $health,
            'smoke' => $smoke,
            'rollback' => in_array($rollback, ['auto', true], true),
            'env' => self::env($at, $settings['env'] ?? [], $problems),
            'database' => $database,
        ];
    }

    /**
     * What goes there by itself: branches, tags or pull requests. Null for the
     * branches is the default one, whatever it is called.
     *
     * @param  list<string>  $problems
     * @return array{branches: list<string>|null, tags: list<string>, pulls: bool}
     */
    private static function on(string $at, mixed $value, array &$problems): array
    {
        $none = ['branches' => [], 'tags' => [], 'pulls' => false];

        if ($value === null) {
            return ['branches' => null] + $none;
        }

        if ($value === 'manual') {
            return $none;
        }

        if ($value === 'pull_request' || $value === ['pull_request']) {
            return ['pulls' => true] + $none;
        }

        if (is_array($value) && ! array_is_list($value)) {
            foreach (array_diff(array_keys($value), ['branches', 'tags']) as $key) {
                $problems[] = $at.': on has '.self::show($key).'. It takes a branch, branches: and tags:, pull_request, or manual.';
            }

            return ['branches' => self::patterns($at, $value['branches'] ?? [], $problems), 'tags' => self::patterns($at, $value['tags'] ?? [], $problems)] + $none;
        }

        return ['branches' => self::patterns($at, $value, $problems)] + $none;
    }

    /**
     * @param  list<string>  $problems
     * @return list<string>
     */
    private static function patterns(string $at, mixed $value, array &$problems): array
    {
        $patterns = [];

        foreach (is_array($value) ? $value : [$value] as $pattern) {
            if (is_int($pattern) || is_float($pattern)) {
                $pattern = (string) $pattern;
            }

            if (! is_string($pattern) || $pattern === 'pull_request' || preg_match('~^[A-Za-z0-9*][A-Za-z0-9._/*+-]{0,199}$~', $pattern) !== 1 || (! str_contains($pattern, '*') && ! GitRepository::isValidBranchName($pattern))) {
                $problems[] = $at.': on has '.self::show($pattern).'. Write a branch, with * for anything: main, release/*.';

                continue;
            }

            $patterns[$pattern] = true;
        }

        return array_map(strval(...), array_keys($patterns));
    }

    /**
     * What goes in the .env there: names of secrets, or names with a value,
     * where $NAME is the secret with that name.
     *
     * @param  list<string>  $problems
     * @return array<string, string>
     */
    private static function env(string $at, mixed $value, array &$problems): array
    {
        $env = [];

        if (! is_array($value)) {
            $problems[] = $at.': env is a list of secrets, or names with their values.';

            return [];
        }

        foreach (array_is_list($value) ? array_map(fn ($name) => [$name, is_string($name) ? '$'.$name : null], $value) : array_map(null, array_keys($value), array_values($value)) as [$name, $item]) {
            if (! is_string($name) || preg_match('/^[A-Z][A-Z0-9_]{0,63}$/', $name) !== 1) {
                $problems[] = $at.': env has '.self::show($name).', which cannot be the name of a variable. Use capital letters, digits and underscores.';

                continue;
            }

            if (is_bool($item)) {
                $item = $item ? 'true' : 'false';
            }

            if (! is_scalar($item) || strpbrk((string) $item, "\r\n\0") !== false) {
                $problems[] = $at.': the value of '.$name.' in env must be one line of text.';

                continue;
            }

            if (str_starts_with((string) $item, '$') && (preg_match(Secret::NAME_PATTERN, substr($item, 1)) !== 1 || Secret::isReservedName(substr($item, 1)))) {
                $problems[] = $at.': '.self::show($item).' in env must be a $ and the name of a secret.';

                continue;
            }

            $env[$name] = (string) $item;
        }

        return $env;
    }

    /**
     * The secrets an environment asks for.
     *
     * @param  array<string, string>  $env
     * @return array<string, string> the name of the secret by the name of the variable
     */
    public static function secrets(array $env): array
    {
        return array_map(fn (string $value) => substr($value, 1), array_filter($env, fn (string $value) => str_starts_with($value, '$')));
    }

    private static function show(mixed $value): string
    {
        return is_scalar($value) ? '"'.mb_strimwidth((string) (is_bool($value) ? ($value ? 'true' : 'false') : $value), 0, 40, '…').'"' : 'this value';
    }
}
