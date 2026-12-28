<?php

namespace App\Services\Deployments;

use App\Enums\AuditAction;
use App\Enums\DeploymentStatus;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Server;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The servers with Cipi, for the administrators: their tokens, and the
 * projects that deploy to them.
 */
final class Servers
{
    public function __construct(private readonly AuditLog $audit) {}

    /**
     * @param  array<string, mixed>  $input  name (only of a new one), url, token, all_projects, projects (ids)
     */
    public function save(?Server $server, array $input, User $by): Server
    {
        $new = $server === null;
        $data = Validator::make($input, [
            ...($new ? ['name' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/', Rule::unique('servers')]] : []),
            'url' => ['required', 'string', 'max:200', function (string $attribute, mixed $value, \Closure $fail) {
                if (self::address((string) $value) === null) {
                    $fail('Write the address of the API of Cipi: https://cipi.example.com. Without https only for an address of your own network.');
                }
            }],
            'token' => [$new ? 'required' : 'nullable', 'string', 'max:500', 'regex:/^[\x21-\x7e]+$/'],
            'all_projects' => ['boolean'],
            'projects' => ['array', 'max:500'],
            'projects.*' => ['integer', 'exists:projects,id'],
        ], [
            'name.regex' => 'Use small letters, digits and dashes: it is what .hub.yml says in cipi://name/app.',
            'name.unique' => 'There is a server with this name already.',
            'token.regex' => 'This is not a token: it has spaces or letters that a token has not.',
        ])->validate();

        $server ??= new Server(['name' => $data['name']]);
        $moved = $server->exists && $server->url !== self::address($data['url']);

        // The token of one server must not be sent to another because somebody changed the address and forgot it
        if ($moved && blank($data['token'] ?? null)) {
            throw ValidationException::withMessages(['token' => 'The address is another one: write the token of that server too.']);
        }

        $server->fill(['url' => self::address($data['url']), 'all_projects' => $data['all_projects'] ?? false] + (blank($data['token'] ?? null) ? [] : ['token' => $data['token']]));
        $changes = $new ? [] : array_keys($server->getDirty());
        $server->save();
        $projects = $server->projects()->sync($server->all_projects ? [] : ($data['projects'] ?? []));

        if ($projects['attached'] !== [] || $projects['detached'] !== []) {
            $changes[] = 'projects';
        }

        if ($new || $changes !== []) {
            $this->audit->record($new ? AuditAction::ServerAdded : AuditAction::ServerChanged, $by, null, $server->name, [
                'address' => $server->url,
                'projects' => $server->all_projects ? 'all' : ($server->projects()->orderBy('slug')->pluck('slug')->implode(', ') ?: 'none'),
                ...($new ? [] : ['changed' => implode(', ', array_unique(array_map(fn (string $field) => match ($field) {
                    'url' => 'address', 'all_projects' => 'projects', default => $field,
                }, $changes)))]),
            ]);
        }

        $this->check($server, $by);

        return $server;
    }

    /** The address as Hub calls it, or null when it is not one it should send a token to. */
    private static function address(string $url): ?string
    {
        $url = (string) preg_replace('~(/api)?/*$~', '', trim($url));
        $parts = parse_url($url);
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if (! is_array($parts) || $host === '' || array_diff(array_keys($parts), ['scheme', 'host', 'port']) !== [] || preg_match('/^[a-z0-9._:-]+$/', $host) !== 1) {
            return null;
        }

        $address = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $near = $host === 'localhost' || ($address && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false);

        return $parts['scheme'] === 'https' || ($parts['scheme'] === 'http' && $near) ? $url : null;
    }

    /** Whether the server is there, takes the token, and tells Hub when something changes. */
    public function check(Server $server, ?User $by = null): bool
    {
        $cipi = new Cipi($server, $by);
        $error = null;

        try {
            $server->version = Str::limit((string) ($cipi->status()['system']['cipi'] ?? ''), 40, '') ?: null;
            $cipi->apps();
        } catch (CipiException $e) {
            $error = $e->getMessage();
        }

        if ($error === null) {
            try {
                $cipi->listen(self::news($server), $server->webhook_secret);
                $server->tells = true;
            } catch (CipiException) {
                // Hub asks by itself: it only learns later of what was done on the server by hand
                $server->tells = false;
            }
        }

        $server->error = $error;
        $server->checked_at = now();
        $server->save();

        return $error === null;
    }

    /** Where Cipi says that something changed. */
    public static function news(Server $server): string
    {
        return url('/cipi/'.$server->key);
    }

    public function remove(Server $server, User $by): void
    {
        $running = Deployment::where('status', DeploymentStatus::Running)->whereIn('environment_id', Environment::where('settings->server', $server->name)->select('id'))->exists();

        if ($running) {
            throw ValidationException::withMessages(['server' => 'A release is going there now. Wait for it to end.']);
        }

        rescue(fn () => (new Cipi($server, $by))->stopListening(), report: false);
        $server->delete();
        $this->audit->record(AuditAction::ServerRemoved, $by, null, $server->name, ['address' => $server->url]);
    }

    /**
     * The environments on a server, of every project.
     *
     * @return list<array<string, mixed>>
     */
    public static function environments(Server $server): array
    {
        return Environment::with('repository.project:id,slug,name')->whereNull('gone_at')->where('settings->server', $server->name)->orderBy('repository_id')->orderBy('position')->get()
            ->filter(fn (Environment $environment) => $server->isOpenTo($environment->repository->project))
            ->map(fn (Environment $environment) => [
                'repository' => $environment->repository->fullName(), 'name' => $environment->name, 'app' => $environment->settings['app'],
                'domain' => $environment->app['domain'] ?? null, 'php' => $environment->app['php'] ?? null, 'error' => $environment->app_error,
                'previews' => $environment->isForPulls() ? $environment->previews()->whereNotNull('app')->count() : null, 'live_at' => $environment->live_at?->getTimestamp(),
            ])->values()->all();
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    public static function projects(): array
    {
        return Project::orderBy('name')->get(['id', 'name'])->map(fn (Project $project) => $project->only('id', 'name'))->all();
    }
}
