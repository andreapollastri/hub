<?php

namespace App\Http\Controllers;

use App\Enums\Ecosystem;
use App\Models\Package;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use App\Services\Packages\PackageDesk;
use App\Services\Packages\PackageView;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Packages section: the private packages of the projects, the mirrored
 * public ones, and what the rules decided about each version.
 */
class PackageController extends Controller
{
    private const PER_PAGE = 50;

    public function __construct(private readonly PackageDesk $desk) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $tab = in_array($request->query('tab'), ['private', 'mirrored', 'review'], true) ? $request->query('tab') : 'private';
        $search = trim((string) $request->query('q', ''));
        $list = PackageView::withCounts(PackageView::visible($user, $tab, $search))->orderBy('name')->paginate(self::PER_PAGE)->withQueryString();

        return Inertia::render('packages/index', [
            'tab' => $tab,
            'search' => $search,
            'packages' => PackageView::lines($list->getCollection()),
            'pages' => ['current' => $list->currentPage(), 'last' => $list->lastPage(), 'total' => $list->total()],
            'counts' => [
                'private' => PackageView::visible($user, 'private')->count(),
                'mirrored' => PackageView::visible($user, 'mirrored')->count(),
                'review' => PackageView::visible($user, 'review')->count(),
            ],
            'registry' => $this->registry(),
            'rules' => PackageView::rules(),
            'repositories' => $this->publishable($user),
            'can' => ['admin' => $user->isAdmin()],
        ]);
    }

    public function show(Request $request, string $ecosystem, string $name): Response
    {
        $package = PackageView::withCounts(Package::query()->visibleTo($request->user()))->where('ecosystem', $ecosystem)->where('name', $name)->firstOrFail();
        $search = trim((string) $request->query('version', ''));
        [$versions, $total] = PackageView::versions($package, $search);
        $manages = PackageDesk::manages($request->user(), $package);

        return Inertia::render('packages/show', [
            'package' => PackageView::detail($package),
            'versions' => $versions,
            'versions_total' => $total,
            'version_search' => $search,
            'advisories' => PackageView::advisories($package),
            'events' => PackageView::events($package),
            'rules' => PackageView::rules(),
            'registry' => $this->registry(),
            // Where it can be shared: the projects of who looks after it
            'projects' => $package->isPrivate() && $manages
                ? $request->user()->projects()->whereKeyNot($package->project_id)->orderBy('name')->get()->map(fn (Project $project) => ['id' => $project->id, 'name' => $project->name])
                : [],
            'can' => ['admin' => $request->user()->isAdmin(), 'manage' => $manages],
        ]);
    }

    /** Start serving a repository as a private Composer package. */
    public function store(Request $request): RedirectResponse
    {
        $repository = Repository::with('project')->findOrFail($request->validate(['repository' => ['required', 'integer']])['repository']);

        return redirect(PackageView::url($this->desk->publish($repository, $request->user())));
    }

    public function destroy(Request $request, Package $package): RedirectResponse
    {
        $this->desk->remove($package, $request->user());

        return redirect('/packages?tab='.($package->isPrivate() ? 'private' : 'mirrored'));
    }

    public function sync(Request $request, Package $package): RedirectResponse
    {
        $this->desk->sync($package, $request->user());

        return back();
    }

    public function status(Request $request, Package $package): RedirectResponse
    {
        $this->desk->setStatus($package, $request->only('status'), $request->user());

        return back();
    }

    public function cooldown(Request $request, Package $package): RedirectResponse
    {
        $this->desk->setCooldown($package, $request->only('days'), $request->user());

        return back();
    }

    public function gate(Request $request, Package $package): RedirectResponse
    {
        $this->desk->setGate($package, $request->only('gated'), $request->user());

        return back();
    }

    public function share(Request $request, Package $package): RedirectResponse
    {
        $this->desk->share($package, $request->user()->projects()->find($request->validate(['project' => ['required', 'integer']])['project']), $request->user());

        return back();
    }

    public function unshare(Request $request, Package $package, int $shared): RedirectResponse
    {
        $this->desk->unshare($package, $package->sharedWith()->findOrFail($shared), $request->user());

        return back();
    }

    public function decide(Request $request, Package $package): RedirectResponse
    {
        $this->desk->decide($package, $request->only('version', 'action', 'note'), $request->user());

        return back();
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
     * @return array<string, mixed>
     */
    private function registry(): array
    {
        return ['composer' => url('/composer'), 'npm' => url('/npm').'/', 'host' => request()->getHttpHost(), 'tokens' => url('/settings/tokens')];
    }
}
