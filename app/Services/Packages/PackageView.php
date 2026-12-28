<?php

namespace App\Services\Packages;

use App\Enums\Ecosystem;
use App\Models\Package;
use App\Models\PackageAdvisory;
use App\Models\PackageEvent;
use App\Models\PackageVersion;
use App\Models\Project;
use App\Models\User;
use App\Services\Packages\Composer\ComposerPackages;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Packages and their versions as the pages and the API show them.
 */
final class PackageView
{
    /** What is needed for a line of a list, asked once. */
    private const WITH = ['project:id,name,slug', 'repository:id,name,slug', 'requester:id,name'];

    /**
     * The packages a person sees: the private ones of their projects, the
     * mirrored ones, or the ones somebody should look at.
     *
     * @param  'private'|'mirrored'|'review'  $which
     * @return Builder<Package>
     */
    public static function visible(User $user, string $which, string $search = ''): Builder
    {
        return Package::query()->visibleTo($user)
            ->when($which === 'private', fn (Builder $q) => $q->where('kind', Package::PRIVATE))
            ->when($which === 'mirrored', fn (Builder $q) => $q->where('kind', Package::MIRROR))
            ->when($which === 'review', fn (Builder $q) => $q->where('kind', Package::MIRROR)->where(fn (Builder $either) => $either
                ->where('status', Package::REQUESTED)
                ->orWhereHas('versions', fn (Builder $v) => $v->whereIn('risk', ['high', 'critical'])->whereNull('decision'))))
            ->when($search !== '', fn (Builder $q) => $q->where('name', 'like', '%'.addcslashes($search, '%_\\').'%'));
    }

    /**
     * @param  Builder<Package>  $query
     * @return Builder<Package>
     */
    public static function withCounts(Builder $query): Builder
    {
        return $query->with(self::WITH)
            ->withCount(['advisories', 'versions as stored_count' => fn (Builder $v) => $v->whereNotNull('archive')])
            ->withCount(['versions as flagged_count' => fn (Builder $v) => $v->whereIn('risk', ['high', 'critical'])->whereNull('decision')]);
    }

    /**
     * The lines of a list.
     *
     * @param  Collection<int, Package>  $packages  with their counts
     * @return Collection<int, array<string, mixed>>
     */
    public static function lines(Collection $packages): Collection
    {
        $installs = self::installs($packages->pluck('id'));
        $policy = Policy::current();

        return $packages->map(fn (Package $package) => self::summary($package, $installs, $policy))->values();
    }

    /**
     * One package, without its versions.
     *
     * @return array<string, mixed>
     */
    public static function detail(Package $package): array
    {
        $policy = Policy::current();

        return self::summary($package, self::installs(collect([$package->id])), $policy) + [
            'checked_at' => $package->checked_at?->getTimestamp(),
            'changed_at' => $package->changed_at?->getTimestamp(),
            'upstream' => $package->isMirror() ? self::upstreamUrl($package) : null,
            'install' => $package->ecosystem === Ecosystem::Composer ? 'composer require '.$package->name : 'npm install '.$package->name,
            'gated' => $package->gated,
            'shared_with' => $package->sharedWith()->orderBy('name')->get()->map(fn (Project $project) => ['id' => $project->id, 'slug' => $project->slug, 'name' => $project->name]),
            'cooldown' => $package->isPrivate() ? null : ['own' => $package->cooldown_days, 'usual' => $policy->usualCooldown($package->name), 'trusted' => $policy->isTrusted($package->name)],
        ];
    }

    /**
     * What is known to be wrong with it, the worst first.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function advisories(Package $package): Collection
    {
        return $package->advisories()->orderByDesc('reported_at')->get()->toBase()
            ->sortByDesc(fn (PackageAdvisory $advisory) => array_search($advisory->severity, ['low', 'medium', 'high', 'critical'], true))
            ->map(fn (PackageAdvisory $advisory) => $advisory->only(['key', 'title', 'link', 'cve', 'severity', 'affected']))->values();
    }

    /**
     * What happened to it lately.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function events(Package $package): Collection
    {
        return $package->events()->with('user:id,name')->latest('id')->limit(30)->get()->toBase()->map(fn (PackageEvent $event) => [
            'action' => $event->action,
            'version' => $event->version,
            'detail' => $event->detail,
            'user' => $event->user?->name,
            'at' => $event->created_at?->getTimestamp(),
        ]);
    }

    /**
     * @param  Collection<string|int, int>  $installs
     * @return array<string, mixed>
     */
    private static function summary(Package $package, Collection $installs, Policy $policy): array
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
            'url' => self::url($package),
        ];
    }

    /**
     * The versions shown on the page of a package, newest first: the latest
     * ones, and every one Hub stored, scanned or decided about.
     *
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    public static function versions(Package $package, string $search = ''): array
    {
        $policy = Policy::current();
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
    private static function installs(Collection $ids): Collection
    {
        return DB::table('package_download_days')->whereIn('package_id', $ids)->where('day', '>=', now()->subDays(30)->toDateString())
            ->groupBy('package_id')->selectRaw('package_id, sum(count) as total')->pluck('total', 'package_id');
    }

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return collect(Policy::current()->toArray())->except('revision')->all();
    }

    public static function url(Package $package): string
    {
        return '/packages/'.$package->ecosystem->value.'/'.$package->name;
    }

    private static function upstreamUrl(Package $package): string
    {
        return $package->ecosystem === Ecosystem::Composer ? 'https://packagist.org/packages/'.$package->name : 'https://www.npmjs.com/package/'.$package->name;
    }
}
