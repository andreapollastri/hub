<?php

namespace App\Services\Server;

/**
 * The updates of Hub itself. hub-admin does them, as root, and writes what it
 * knows in a file; this reads the file and passes on what an administrator
 * asks. Two channels: "stable" follows the release tags, "beta" the head of
 * the main branch.
 */
class Updates
{
    public function __construct(private readonly HubAdmin $admin) {}

    /** Hub updates itself on this server. A copy for development, or one installed by hand, does not. */
    public function managed(): bool
    {
        return $this->admin->present() && $this->state() !== [];
    }

    public function running(): bool
    {
        return HubAdmin::alive($this->state());
    }

    /** @return array<string, mixed> */
    public function state(): array
    {
        return HubAdmin::state((string) config('hub.server.update_state'));
    }

    /** @return array<string, mixed> for the page */
    public function present(): array
    {
        $state = $this->state();
        $running = $this->running();
        $status = $state['status'] ?? null;

        return [
            'managed' => $this->managed(),
            'channel' => $this->text('channel') ?? 'stable',
            'automatic' => (bool) ($state['auto'] ?? false),
            'nightly' => $this->text('nightly') ?? '',
            'version' => $this->text('version'),
            'installed' => $this->build('current'),
            'newest' => $this->build($this->text('channel') === 'beta' ? 'main' : 'latest'),
            'available' => ($state['update_available'] ?? false) === true ? $this->text('target') : null,
            'changelog' => $this->page('/blob/HEAD/CHANGELOG.md'),
            'waiting' => $this->waiting(),
            'checked_at' => HubAdmin::time($state['checked_at'] ?? null),
            'running' => $running,
            'message' => $this->text('message'),
            'last' => $status === null || $running ? null : [
                'status' => $status === 'running' ? 'failed' : $status,
                'message' => $status === 'running' ? 'The update was cut short, by a restart of the server perhaps. The next one makes it good.' : $this->text('message'),
                'finished_at' => HubAdmin::time($state['finished_at'] ?? $state['started_at'] ?? null),
                'automatic' => (bool) ($state['automatic'] ?? false),
                'log' => array_values(array_filter((array) ($state['log'] ?? []), is_string(...))),
            ],
        ];
    }

    public function check(): void
    {
        $this->admin->run(['update', 'check']);
    }

    /** It goes on by itself: the web server that asks is restarted on the way. */
    public function start(bool $force): void
    {
        $this->admin->run($force ? ['update', 'start', '--force'] : ['update', 'start']);
    }

    public function follow(string $channel): void
    {
        $this->admin->run(['update', 'channel', $channel === 'beta' ? 'beta' : 'stable']);
    }

    public function automatic(bool $on): void
    {
        $this->admin->run(['update', 'auto', $on ? 'on' : 'off']);
    }

    /** Why the newest build is not offered. */
    private function waiting(): ?string
    {
        [$current, $target] = [$this->text('current'), $this->text('target')];

        return match ($this->text('waiting_reason')) {
            'no-release' => "There is no release of Hub yet: it stays on {$current} until there is one.",
            'behind' => "Hub runs {$current}, newer than {$target}: it stays there until a newer build of this channel contains it.",
            'diverged' => "{$target} does not contain the installed {$current}, because their histories differ. Force update installs it anyway.",
            'unreachable' => 'The repository of Hub did not answer at the last check.',
            default => null,
        };
    }

    /** @return array{name: string, url: string|null}|null */
    private function build(string $key): ?array
    {
        $name = $this->text($key);

        if ($name === null) {
            return null;
        }

        $page = preg_match('/-([0-9a-f]{7})$/', $name, $commit) === 1 ? '/commit/'.$commit[1] : '/releases/tag/'.$name;

        return ['name' => $name, 'url' => $this->page($page)];
    }

    /** A page of the repository Hub is installed from, when it has pages. */
    private function page(string $path): ?string
    {
        $repository = $this->text('repository') ?? '';

        return str_starts_with($repository, 'https://') ? $repository.$path : null;
    }

    private function text(string $key): ?string
    {
        $value = $this->state()[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
