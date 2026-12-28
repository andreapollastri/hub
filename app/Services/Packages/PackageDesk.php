<?php

namespace App\Services\Packages;

use App\Enums\AuditAction;
use App\Enums\Ecosystem;
use App\Models\Package;
use App\Models\PackageEvent;
use App\Models\PackageVersion;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Packages\Composer\ComposerPackages;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * What people decide about packages, from the pages and from the API. Who may
 * is checked here: the managers of its project for a private package, the
 * administrators for a mirrored one and for the rules.
 */
final class PackageDesk
{
    private const LISTS = ['trusted', 'denied', 'allowed', 'reserved', 'direct'];

    public function __construct(private readonly Registry $registry, private readonly ComposerPackages $composer, private readonly Advisories $advisories, private readonly AuditLog $audit) {}

    /** Who may sync or delete a package. */
    public static function manages(User $user, Package $package): bool
    {
        return $package->isMirror() ? $user->isAdmin() : (bool) $package->project?->roleOf($user)?->canManage();
    }

    /** Start serving a repository as a private Composer package. */
    public function publish(Repository $repository, User $by): Package
    {
        abort_unless((bool) $repository->project->roleOf($by)?->canManage(), 403);

        try {
            return $this->composer->publish($repository, $by);
        } catch (Refused $e) {
            throw ValidationException::withMessages(['repository' => $e->getMessage()]);
        }
    }

    public function remove(Package $package, User $by): void
    {
        abort_unless(self::manages($by, $package), 403, $package->isMirror() ? 'This is for administrators.' : '');

        // The history of a mirror goes with it: the line that stays says who removed what.
        $this->registry->mirror($package->ecosystem)->forget($package);
        $package->delete();

        $event = new PackageEvent(['action' => PackageEvent::REMOVED, 'detail' => $package->ecosystem->label().' '.$package->name]);
        $event->user_id = $by->id;
        $event->created_at = now();
        $event->save();
        $this->audit->record(AuditAction::PackageRemoved, $by, $package->repository ?? $package->project, $package->name);
    }

    /** Ask the public registry again, now, for news and advisories. */
    public function sync(Package $package, User $by): void
    {
        abort_unless(self::manages($by, $package), 403, $package->isMirror() ? 'This is for administrators.' : '');

        if ($package->isPrivate()) {
            $this->composer->index($package);
        } else {
            $this->registry->mirror($package->ecosystem)->refresh($package, force: true);
            rescue(fn () => $this->advisories->refresh([$package->refresh()]));
        }
    }

    /**
     * Approve a package that waits for review, block one, or open it again.
     *
     * @param  array<string, mixed>  $input  status
     */
    public function setStatus(Package $package, array $input, User $by): void
    {
        $this->onlyAdministrators($package, $by);
        $status = Validator::make($input, ['status' => ['required', Rule::in([Package::ACTIVE, Package::BLOCKED])]])->validate()['status'];

        if ($package->status !== $status) {
            $package->record($status === Package::BLOCKED ? PackageEvent::BLOCKED : PackageEvent::APPROVED, $by);
            $package->forceFill(['status' => $status, 'revision' => $package->revision + 1])->save();
        }
    }

    /**
     * Give a mirrored package a waiting time of its own, none at all, or the
     * one of the rules again.
     *
     * @param  array<string, mixed>  $input  days, or null
     */
    public function setCooldown(Package $package, array $input, User $by): void
    {
        $this->onlyAdministrators($package, $by);
        $data = Validator::make($input, ['days' => ['present', 'nullable', 'integer', 'min:0', 'max:'.Policy::LONGEST_COOLDOWN]])->validate();
        $days = $data['days'] === null ? null : (int) $data['days'];

        if ($package->cooldown_days !== $days) {
            $detail = match ($days) {
                null => 'As the rules say',
                0 => 'None: new releases are served at once',
                default => $days.' '.str('day')->plural($days),
            };

            $package->forceFill(['cooldown_days' => $days, 'revision' => $package->revision + 1])->save();
            $package->record(PackageEvent::COOLDOWN, $by, null, $detail);
            $this->audit->record(AuditAction::PackageRulesChanged, $by, null, 'waiting time of '.$package->name.': '.lcfirst($detail));
        }
    }

    /**
     * Whether new versions of a private package wait for a pipeline that
     * passes. For npm: whether only a pipeline publishes them.
     *
     * @param  array<string, mixed>  $input  gated
     */
    public function setGate(Package $package, array $input, User $by): void
    {
        $this->onlyManagers($package, $by);
        $gated = (bool) Validator::make($input, ['gated' => ['required', 'boolean']])->validate()['gated'];

        if ($package->gated !== $gated) {
            $package->forceFill(['gated' => $gated])->save();
            $this->composer->index($package);
            $this->changed($by, $package, PackageEvent::GATED, $gated ? 'New versions wait for their pipeline' : 'New versions come out at once');
        }
    }

    /**
     * Let another project install a private package: its members, its
     * pipelines and its servers.
     *
     * @param  Project|null  $project  one of the projects of who asks
     */
    public function share(Package $package, ?Project $project, User $by): void
    {
        $this->onlyManagers($package, $by);

        if ($project === null || $project->id === $package->project_id) {
            throw ValidationException::withMessages(['project' => 'Choose one of your projects.']);
        }

        if ($package->sharedWith()->syncWithoutDetaching([$project->id])['attached'] !== []) {
            $this->changed($by, $package, PackageEvent::SHARED, 'Shared with '.$project->name);
        }
    }

    public function unshare(Package $package, Project $project, User $by): void
    {
        $this->onlyManagers($package, $by);
        $package->sharedWith()->detach($project);
        $this->changed($by, $package, PackageEvent::SHARED, 'No longer shared with '.$project->name);
    }

    /**
     * Decide about one version: approve it whatever the rules say, block it,
     * give it back to the rules, or forget what was stored for it.
     *
     * @param  array<string, mixed>  $input  version, action, note
     */
    public function decide(Package $package, array $input, User $by): void
    {
        $data = Validator::make($input, [
            'version' => ['required', 'string', 'max:255'],
            'action' => ['required', Rule::in(['approve', 'block', 'clear', 'refetch', 'delete', 'release'])],
            'note' => ['nullable', 'string', 'max:500'],
        ])->validate();
        ['version' => $version, 'action' => $action] = $data;

        match ($action) {
            'delete' => $this->unpublish($package, $version, $by),
            'release' => $this->release($package, $version, $by),
            default => $this->rule($package, $version, $action, $data['note'] ?? null, $by),
        };
    }

    /** Take one version of a private npm package away. */
    private function unpublish(Package $package, string $version, User $by): void
    {
        $this->onlyManagers($package, $by);
        abort_unless($package->ecosystem === Ecosystem::Npm, 403);

        $row = $package->versions()->where('version', $version)->firstOrFail();
        @unlink((string) $row->archivePath());
        $row->delete();

        $tags = array_filter((array) $package->tags, fn ($target) => $target !== $version);
        $package->forceFill(['tags' => $tags, 'latest_version' => $tags['latest'] ?? null, 'versions_count' => $package->versions()->count(), 'revision' => $package->revision + 1])->save();
        $package->record(PackageEvent::REMOVED, $by, $version);
    }

    /** A version that waits for its pipeline, and does not have to any more. */
    private function release(Package $package, string $version, User $by): void
    {
        $this->onlyManagers($package, $by);
        $package->versions()->where('version', $version)->where('held', true)->firstOrFail()->forceFill(['held' => false])->save();
        $this->composer->index($package);
        $package->record(PackageEvent::RELEASED, $by, $version);
    }

    private function rule(Package $package, string $version, string $action, ?string $note, User $by): void
    {
        $this->onlyAdministrators($package, $by);
        abort_unless(isset(Summary::versions($package)[$version]), 404);

        $row = $package->versions()->firstOrCreate(['version' => $version]);
        $row->setRelation('package', $package);

        if ($action === 'refetch') {
            @unlink((string) $row->archivePath());
            $row->findings()->delete();
            $row->forceFill(['archive' => null, 'archive_size' => null, 'archive_sha256' => null, 'reference' => null, 'scanned_at' => null, 'scanner' => null, 'risk' => null])->save();
        } else {
            $row->forceFill([
                'decision' => ['approve' => PackageVersion::APPROVED, 'block' => PackageVersion::BLOCKED, 'clear' => null][$action],
                'decided_by' => $action === 'clear' ? null : $by->id,
                'decided_at' => $action === 'clear' ? null : now(),
                'decision_note' => $action === 'clear' ? null : $note,
            ])->save();
        }

        $package->touchRevision();
        $package->record(['approve' => PackageEvent::APPROVED, 'block' => PackageEvent::BLOCKED, 'clear' => PackageEvent::CLEARED, 'refetch' => PackageEvent::CLEARED][$action],
            $by, $version, $action === 'refetch' ? 'Stored archive forgotten: it is fetched and scanned again' : $note);
    }

    /**
     * The rules of the registry, all of them at once.
     *
     * @param  array<string, mixed>  $input
     */
    public function setRules(array $input, User $by): void
    {
        abort_unless($by->isAdmin(), 403, 'This is for administrators.');

        $pattern = ['string', 'max:214', 'regex:'.Policy::PATTERN];
        $data = Validator::make($input, [
            'composer_mirror' => ['required', 'boolean'],
            'npm_mirror' => ['required', 'boolean'],
            'new_packages' => ['required', Rule::in(['allow', 'review'])],
            'cooldown_days' => ['required', 'integer', 'min:0', 'max:'.Policy::LONGEST_COOLDOWN],
            'advisories' => ['required', Rule::in([Severity::OFF, ...Severity::LEVELS])],
            'scan' => ['required', Rule::in([Severity::OFF, 'medium', 'high', 'critical'])],
            'dev_versions' => ['required', 'boolean'],
            'install_scripts' => ['required', Rule::in(['allow', 'block'])],
            ...collect(self::LISTS)->mapWithKeys(fn (string $list) => [$list => ['present', 'array', 'max:500'], $list.'.*' => $pattern])->all(),
        ], [
            '*.*.regex' => 'Write names such as spatie/laravel-pdf, spatie/* or @acme/*.',
        ])->validate();

        $before = Policy::current();
        $after = Policy::fromArray(collect($data)->map(fn ($value) => is_array($value) ? array_values(array_unique($value)) : $value)->all() + ['revision' => $before->revision]);
        $changed = array_keys(array_filter(collect($after->toArray())->except('revision')->all(), fn ($value, $key) => $value !== $before->toArray()[$key], ARRAY_FILTER_USE_BOTH));

        if ($changed === []) {
            return;
        }

        $names = implode(', ', array_map(fn (string $key) => str_replace('_', ' ', $key), $changed));
        $after->save();

        $event = new PackageEvent(['action' => PackageEvent::RULES, 'detail' => 'Changed: '.$names]);
        $event->user_id = $by->id;
        $event->created_at = now();
        $event->save();
        $this->audit->record(AuditAction::PackageRulesChanged, $by, null, $names);
    }

    private function changed(User $by, Package $package, string $event, string $detail): void
    {
        $package->record($event, $by, null, $detail);
        $this->audit->record(AuditAction::PackageRulesChanged, $by, $package->repository ?? $package->project, $package->name.': '.lcfirst($detail));
    }

    private function onlyManagers(Package $package, User $by): void
    {
        abort_unless($package->isPrivate() && self::manages($by, $package), 403);
    }

    private function onlyAdministrators(Package $package, User $by): void
    {
        abort_unless($package->isMirror() && $by->isAdmin(), 403, 'This is for administrators.');
    }
}
