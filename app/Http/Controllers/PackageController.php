<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Enums\Ecosystem;
use App\Models\Package;
use App\Models\PackageEvent;
use App\Models\PackageVersion;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Packages\Advisories;
use App\Services\Packages\Composer\ComposerPackages;
use App\Services\Packages\Policy;
use App\Services\Packages\PolicyEngine;
use App\Services\Packages\Refused;
use App\Services\Packages\Registry;
use App\Services\Packages\Summary;
use App\Services\Packages\Verdict;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Packages section: the private packages of the projects, the mirrored
 * public ones, and what the rules decided about each version.
 */
class PackageController extends Controller
{
    private const PER_PAGE = 50;

    public function index(Request $request): Response
    {
        $user = $request->user();
        $tab = in_array($request->query('tab'), ['private', 'mirrored', 'review'], true) ? $request->query('tab') : 'private';
        $search = trim((string) $request->query('q', ''));

        $visible = fn (): Builder => Package::query()->visibleTo($user);
        $needsReview = fn (Builder $query) => $query->where('kind', Package::MIRROR)->where(fn (Builder $q) => $q
            ->where('status', Package::REQUESTED)
            ->orWhereHas('versions', fn (Builder $v) => $v->whereIn('risk', ['high', 'critical'])->whereNull('decision')));

        $list = $visible()
            ->when($tab === 'private', fn (Builder $q) => $q->where('kind', Package::PRIVATE))
            ->when($tab === 'mirrored', fn (Builder $q) => $q->where('kind', Package::MIRROR))
            ->when($tab === 'review', $needsReview)
            ->when($search !== '', fn (Builder $q) => $q->where('name', 'like', '%'.addcslashes($search, '%_\\').'%'))
            ->with(['project:id,name,slug', 'repository:id,name,slug', 'requester:id,name'])
            ->withCount(['advisories', 'versions as stored_count' => fn (Builder $v) => $v->whereNotNull('archive')])
            ->withCount(['versions as flagged_count' => fn (Builder $v) => $v->whereIn('risk', ['high', 'critical'])->whereNull('decision')])
            ->orderBy('name')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $installs = $this->installs($list->getCollection()->pluck('id'));
        $policy = Policy::current();

        return Inertia::render('packages/index', [
            'tab' => $tab,
            'search' => $search,
            'packages' => $list->getCollection()->map(fn (Package $package) => $this->summary($package, $installs, $policy))->values(),
            'pages' => ['current' => $list->currentPage(), 'last' => $list->lastPage(), 'total' => $list->total()],
            'counts' => [
                'private' => $visible()->where('kind', Package::PRIVATE)->count(),
                'mirrored' => $visible()->where('kind', Package::MIRROR)->count(),
                'review' => $needsReview($visible())->count(),
            ],
            'registry' => $this->registry(),
            'rules' => $this->rules($policy),
            'repositories' => $this->publishable($user),
            'can' => ['admin' => $user->isAdmin()],
        ]);
    }

    public function show(Request $request, string $ecosystem, string $name, Registry $registry): Response
    {
        $package = Package::query()->visibleTo($request->user())->where('ecosystem', $ecosystem)->where('name', $name)
            ->with(['project:id,name,slug', 'repository:id,name,slug', 'requester:id,name'])
            ->withCount(['advisories', 'versions as stored_count' => fn (Builder $v) => $v->whereNotNull('archive')])
            ->withCount(['versions as flagged_count' => fn (Builder $v) => $v->whereIn('risk', ['high', 'critical'])->whereNull('decision')])
            ->firstOrFail();

        $policy = Policy::current();
        $search = trim((string) $request->query('version', ''));
        [$versions, $total] = $this->versions($package, $policy, $search);

        return Inertia::render('packages/show', [
            'package' => $this->summary($package, $this->installs(collect([$package->id])), $policy) + [
                'checked_at' => $package->checked_at?->getTimestamp(),
                'changed_at' => $package->changed_at?->getTimestamp(),
                'upstream' => $package->isMirror() ? $this->upstreamUrl($package) : null,
                'install' => $package->ecosystem === Ecosystem::Composer ? 'composer require '.$package->name : 'npm install '.$package->name,
                'gated' => $package->gated,
                'shared_with' => $package->sharedWith()->orderBy('name')->get()->map(fn (Project $project) => ['id' => $project->id, 'name' => $project->name]),
                'cooldown' => $package->isPrivate() ? null : ['own' => $package->cooldown_days, 'usual' => $policy->usualCooldown($package->name), 'trusted' => $policy->isTrusted($package->name)],
            ],
            'versions' => $versions,
            'versions_total' => $total,
            'version_search' => $search,
            'advisories' => $package->advisories()->orderByDesc('reported_at')->get()
                ->sortByDesc(fn ($advisory) => array_search($advisory->severity, ['low', 'medium', 'high', 'critical'], true))
                ->map(fn ($advisory) => $advisory->only(['key', 'title', 'link', 'cve', 'severity', 'affected']))->values(),
            'events' => $package->events()->with('user:id,name')->latest('id')->limit(30)->get()->map(fn (PackageEvent $event) => [
                'action' => $event->action,
                'version' => $event->version,
                'detail' => $event->detail,
                'user' => $event->user?->name,
                'at' => $event->created_at?->getTimestamp(),
            ]),
            'rules' => $this->rules($policy),
            'registry' => $this->registry(),
            // Where it can be shared: the projects of who looks after it
            'projects' => $package->isPrivate() && $this->manages($request->user(), $package)
                ? $request->user()->projects()->whereKeyNot($package->project_id)->orderBy('name')->get()->map(fn (Project $project) => ['id' => $project->id, 'name' => $project->name])
                : [],
            'can' => ['admin' => $request->user()->isAdmin(), 'manage' => $this->manages($request->user(), $package)],
        ]);
    }

    /**
     * Start serving a repository as a private Composer package.
     */
    public function store(Request $request, ComposerPackages $packages): RedirectResponse
    {
        $data = $request->validate(['repository' => ['required', 'integer']]);
        $repository = Repository::with('project')->findOrFail($data['repository']);

        abort_unless((bool) $repository->project->roleOf($request->user())?->canManage(), 403);

        try {
            $package = $packages->publish($repository, $request->user());
        } catch (Refused $e) {
            throw ValidationException::withMessages(['repository' => $e->getMessage()]);
        }

        return redirect($this->url($package));
    }

    public function destroy(Request $request, Package $package, Registry $registry): RedirectResponse
    {
        abort_unless($this->manages($request->user(), $package), 403);

        // The history of a mirror goes with it: the line that stays says who removed what.
        $registry->mirror($package->ecosystem)->forget($package);
        $package->delete();

        $event = new PackageEvent(['action' => PackageEvent::REMOVED, 'detail' => $package->ecosystem->label().' '.$package->name]);
        $event->user_id = $request->user()->id;
        $event->created_at = now();
        $event->save();
        app(AuditLog::class)->record(AuditAction::PackageRemoved, $request->user(), $package->repository ?? $package->project, $package->name);

        return redirect('/packages?tab='.($package->isPrivate() ? 'private' : 'mirrored'));
    }

    /**
     * Ask the public registry again, now, for news and advisories.
     */
    public function sync(Request $request, Package $package, Registry $registry, Advisories $advisories, ComposerPackages $composer): RedirectResponse
    {
        abort_unless($this->manages($request->user(), $package), 403);

        if ($package->isPrivate()) {
            $composer->index($package);
        } else {
            $registry->mirror($package->ecosystem)->refresh($package, force: true);
            rescue(fn () => $advisories->refresh([$package->refresh()]));
        }

        return back();
    }

    /**
     * Approve a package that waits for review, block one, or open it again.
     */
    public function status(Request $request, Package $package): RedirectResponse
    {
        abort_unless($request->user()->isAdmin() && $package->isMirror(), 403);

        $data = $request->validate(['status' => ['required', Rule::in([Package::ACTIVE, Package::BLOCKED])]]);

        if ($package->status !== $data['status']) {
            $package->record($data['status'] === Package::BLOCKED ? PackageEvent::BLOCKED : PackageEvent::APPROVED, $request->user());
            $package->forceFill(['status' => $data['status'], 'revision' => $package->revision + 1])->save();
        }

        return back();
    }

    /**
     * Give a mirrored package a waiting time of its own, none at all, or the
     * one of the rules again.
     */
    public function cooldown(Request $request, Package $package): RedirectResponse
    {
        abort_unless($request->user()->isAdmin() && $package->isMirror(), 403);

        $data = $request->validate(['days' => ['present', 'nullable', 'integer', 'min:0', 'max:'.Policy::LONGEST_COOLDOWN]]);
        $days = $data['days'] === null ? null : (int) $data['days'];

        if ($package->cooldown_days !== $days) {
            $detail = match ($days) {
                null => 'As the rules say',
                0 => 'None: new releases are served at once',
                default => $days.' '.str('day')->plural($days),
            };

            $package->forceFill(['cooldown_days' => $days, 'revision' => $package->revision + 1])->save();
            $package->record(PackageEvent::COOLDOWN, $request->user(), null, $detail);
            app(AuditLog::class)->record(AuditAction::PackageRulesChanged, $request->user(), null, 'waiting time of '.$package->name.': '.lcfirst($detail));
        }

        return back();
    }

    /**
     * Whether new versions of a private package wait for a pipeline that
     * passes. For npm: whether only a pipeline publishes them.
     */
    public function gate(Request $request, Package $package, ComposerPackages $composer): RedirectResponse
    {
        abort_unless($package->isPrivate() && $this->manages($request->user(), $package), 403);

        $gated = $request->validate(['gated' => ['required', 'boolean']])['gated'];

        if ($package->gated !== (bool) $gated) {
            $package->forceFill(['gated' => $gated])->save();
            $composer->index($package);
            $this->changed($request->user(), $package, PackageEvent::GATED, $gated ? 'New versions wait for their pipeline' : 'New versions come out at once');
        }

        return back();
    }

    /**
     * Let another project install a private package: its members, its
     * pipelines and its servers.
     */
    public function share(Request $request, Package $package): RedirectResponse
    {
        abort_unless($package->isPrivate() && $this->manages($request->user(), $package), 403);

        $project = $request->user()->projects()->whereKeyNot($package->project_id)->find($request->validate(['project' => ['required', 'integer']])['project'])
            ?? throw ValidationException::withMessages(['project' => 'Choose one of your projects.']);

        if ($package->sharedWith()->syncWithoutDetaching([$project->id])['attached'] !== []) {
            $this->changed($request->user(), $package, PackageEvent::SHARED, 'Shared with '.$project->name);
        }

        return back();
    }

    public function unshare(Request $request, Package $package, int $shared): RedirectResponse
    {
        abort_unless($package->isPrivate() && $this->manages($request->user(), $package), 403);

        $project = $package->sharedWith()->findOrFail($shared);
        $package->sharedWith()->detach($project);
        $this->changed($request->user(), $package, PackageEvent::SHARED, 'No longer shared with '.$project->name);

        return back();
    }

    private function changed(User $by, Package $package, string $event, string $detail): void
    {
        $package->record($event, $by, null, $detail);
        app(AuditLog::class)->record(AuditAction::PackageRulesChanged, $by, $package->repository ?? $package->project, $package->name.': '.lcfirst($detail));
    }

    /**
     * Decide about one version: approve it whatever the rules say, block it,
     * give it back to the rules, or forget what was stored for it.
     */
    public function decide(Request $request, Package $package, Registry $registry, ComposerPackages $composer): RedirectResponse
    {
        $data = $request->validate([
            'version' => ['required', 'string', 'max:255'],
            'action' => ['required', Rule::in(['approve', 'block', 'clear', 'refetch', 'delete', 'release'])],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $user = $request->user();
        $version = $data['version'];

        if ($data['action'] === 'delete') {
            // Unpublish one version of a private npm package.
            abort_unless($package->isPrivate() && $package->ecosystem === Ecosystem::Npm && $this->manages($user, $package), 403);

            $row = $package->versions()->where('version', $version)->firstOrFail();
            @unlink((string) $row->archivePath());
            $row->delete();

            $tags = array_filter((array) $package->tags, fn ($target) => $target !== $version);
            $package->forceFill(['tags' => $tags, 'latest_version' => $tags['latest'] ?? null, 'versions_count' => $package->versions()->count(), 'revision' => $package->revision + 1])->save();
            $package->record(PackageEvent::REMOVED, $user, $version);

            return back();
        }

        if ($data['action'] === 'release') {
            // A version that waits for its pipeline, and does not have to any more.
            abort_unless($package->isPrivate() && $this->manages($user, $package), 403);

            $package->versions()->where('version', $version)->where('held', true)->firstOrFail()->forceFill(['held' => false])->save();
            $composer->index($package);
            $package->record(PackageEvent::RELEASED, $user, $version);

            return back();
        }

        abort_unless($user->isAdmin() && $package->isMirror(), 403);
        abort_unless(isset(Summary::versions($package)[$version]), 404);

        $row = $package->versions()->firstOrCreate(['version' => $version]);
        $row->setRelation('package', $package);

        if ($data['action'] === 'refetch') {
            @unlink((string) $row->archivePath());
            $row->findings()->delete();
            $row->forceFill(['archive' => null, 'archive_size' => null, 'archive_sha256' => null, 'reference' => null, 'scanned_at' => null, 'scanner' => null, 'risk' => null])->save();
        } else {
            $row->forceFill([
                'decision' => ['approve' => PackageVersion::APPROVED, 'block' => PackageVersion::BLOCKED, 'clear' => null][$data['action']],
                'decided_by' => $data['action'] === 'clear' ? null : $user->id,
                'decided_at' => $data['action'] === 'clear' ? null : now(),
                'decision_note' => $data['action'] === 'clear' ? null : ($data['note'] ?? null),
            ])->save();
        }

        $package->touchRevision();
        $package->record(['approve' => PackageEvent::APPROVED, 'block' => PackageEvent::BLOCKED, 'clear' => PackageEvent::CLEARED, 'refetch' => PackageEvent::CLEARED][$data['action']],
            $user, $version, $data['action'] === 'refetch' ? 'Stored archive forgotten: it is fetched and scanned again' : ($data['note'] ?? null));

        return back();
    }

    /**
     * @param  Collection<string|int, int>  $installs
     * @return array<string, mixed>
     */
    private function summary(Package $package, Collection $installs, Policy $policy): array
    {
        return [
            'id' => $package->id,
            'ecosystem' => $package->ecosystem->value,
            'name' => $package->name,
            'kind' => $package->kind,
            'status' => $package->status,
            'description' => $package->description,
            'latest' => $package->latest_version,
            'versions_count' => $package->versions_count,
            'stored_count' => (int) $package->stored_count,
            'flagged_count' => (int) $package->flagged_count,
            'advisories_count' => (int) $package->advisories_count,
            'installs' => (int) ($installs[$package->id] ?? 0),
            'source' => $package->project === null ? null : [
                'project' => $package->project->name,
                'project_slug' => $package->project->slug,
                'repository' => $package->repository?->name,
                'repository_slug' => $package->repository?->slug,
            ],
            'requested_by' => $package->requester?->name,
            'direct' => $package->isMirror() && $policy->isDirect($package->name),
            'synced_at' => ($package->isMirror() ? $package->checked_at : $package->changed_at)?->getTimestamp(),
            'created_at' => $package->created_at?->getTimestamp(),
            'error' => $package->sync_error,
            'url' => $this->url($package),
        ];
    }

    /**
     * The versions shown on the page of a package, newest first: the latest
     * ones, and every one Hub stored, scanned or decided about.
     *
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    private function versions(Package $package, Policy $policy, string $search): array
    {
        $rows = $package->versions()->with(['findings', 'decider:id,name'])->get()->keyBy('version');

        if ($package->isPrivate()) {
            $known = $rows->map(fn (PackageVersion $row) => ['released' => $row->released_at?->getTimestamp(), 'reference' => $row->reference, 'dev' => ! empty($row->metadata['dev']), 'scripts' => false])->all();
            $composer = app(ComposerPackages::class);
            $verdicts = $rows->map(fn (PackageVersion $row) => $row->held ? Verdict::held('pipeline', $composer->waitsFor($package, $row)) : Verdict::allowed())->all();
        } else {
            $known = Summary::versions($package);
            $verdicts = (new PolicyEngine($policy))->verdicts($package, $known);
        }

        $total = count($known);

        if ($search !== '') {
            $known = array_filter($known, fn ($version) => str_contains((string) $version, $search), ARRAY_FILTER_USE_KEY);
        }

        uasort($known, fn (array $a, array $b) => [$a['dev'], -($a['released'] ?? 0)] <=> [$b['dev'], -($b['released'] ?? 0)]);

        $shown = [];
        $others = 0;

        foreach ($known as $version => $info) {
            $version = (string) $version;

            if ($rows->has($version) || $search !== '' || $others++ < 15) {
                $shown[$version] = $info;
            }

            if (count($shown) >= 200) {
                break;
            }
        }

        $engine = new PolicyEngine($policy);
        $advisories = $package->isMirror() ? $package->advisories()->get() : collect();
        $list = [];

        foreach ($shown as $version => $info) {
            $row = $rows->get($version);

            $list[] = [
                'version' => $version,
                'released_at' => $info['released'],
                'dev' => $info['dev'],
                'scripts' => $info['scripts'],
                'verdict' => ['status' => $verdicts[$version]->status, 'code' => $verdicts[$version]->code, 'reason' => $verdicts[$version]->reason],
                'stored' => $package->isPrivate() || ($row !== null && $row->archive !== null),
                'size' => $row?->archive_size,
                'reference' => $row?->reference ?? $info['reference'],
                'scanned_at' => $row?->scanned_at?->getTimestamp(),
                'risk' => $row?->risk,
                'downloads' => (int) ($row?->downloads ?? 0),
                'decision' => $row?->decision,
                'decided_by' => $row?->decider?->name,
                'note' => $row?->decision_note,
                'findings' => $row === null ? [] : $row->findings->map->only(['rule', 'severity', 'title', 'file', 'line', 'excerpt'])->values(),
                'advisories' => $advisories->isEmpty() ? [] : $engine->affecting($package, $version, $advisories)->map->only(['key', 'cve', 'severity'])->values(),
            ];
        }

        return [$list, $total];
    }

    /**
     * Downloads of each package in the last thirty days.
     *
     * @param  Collection<int, int>  $ids
     * @return Collection<string|int, int>
     */
    private function installs(Collection $ids): Collection
    {
        return DB::table('package_download_days')->whereIn('package_id', $ids)->where('day', '>=', now()->subDays(30)->toDateString())
            ->groupBy('package_id')->selectRaw('package_id, sum(count) as total')->pluck('total', 'package_id');
    }

    /**
     * Repositories the user may publish as a Composer package.
     *
     * @return list<array{id: int, label: string}>
     */
    private function publishable(User $user): array
    {
        $projects = $user->projects()->get()->filter(fn ($project) => in_array($project->pivot->role, ['owner', 'maintainer'], true));
        $taken = Package::where('ecosystem', Ecosystem::Composer->value)->whereNotNull('repository_id')->pluck('repository_id');

        return Repository::whereIn('project_id', $projects->pluck('id'))->whereNotIn('id', $taken)->with('project:id,name')->orderBy('name')->get()
            ->map(fn (Repository $repository) => ['id' => $repository->id, 'label' => $repository->project->name.' / '.$repository->name])->all();
    }

    /**
     * Who may sync or delete a package: the managers of its project for a
     * private one, the administrators for a mirror.
     */
    private function manages(User $user, Package $package): bool
    {
        return $package->isMirror() ? $user->isAdmin() : (bool) $package->project?->roleOf($user)?->canManage();
    }

    /**
     * @return array<string, mixed>
     */
    private function registry(): array
    {
        return ['composer' => url('/composer'), 'npm' => url('/npm').'/', 'host' => request()->getHttpHost(), 'tokens' => url('/settings/tokens')];
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(Policy $policy): array
    {
        return collect($policy->toArray())->except('revision')->all();
    }

    private function url(Package $package): string
    {
        return '/packages/'.$package->ecosystem->value.'/'.$package->name;
    }

    private function upstreamUrl(Package $package): string
    {
        return $package->ecosystem === Ecosystem::Composer ? 'https://packagist.org/packages/'.$package->name : 'https://www.npmjs.com/package/'.$package->name;
    }
}
