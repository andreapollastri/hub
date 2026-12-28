<?php

namespace App\Http\Controllers\Api;

use App\Models\Package;
use App\Models\Repository;
use App\Models\User;
use App\Services\Packages\PackageDesk;
use App\Services\Packages\PackageView;
use App\Services\Packages\Policy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * The packages of the registry, and the rules that guard them. To install
 * them, Composer and npm have addresses of their own.
 */
class PackageController extends Controller
{
    public function __construct(private readonly PackageDesk $desk) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate(['kind' => ['in:private,mirrored,review'], 'q' => ['nullable', 'string', 'max:100']]);
        $page = PackageView::withCounts(PackageView::visible($request->user(), $data['kind'] ?? 'private', trim((string) ($data['q'] ?? ''))))->orderBy('name')->orderBy('id')->simplePaginate($this->perPage($request));
        $lines = PackageView::lines($page->getCollection())->keyBy('id');

        return $this->page($page, fn (Package $package) => self::linked($lines[$package->id]));
    }

    public function show(Request $request, string $ecosystem, string $name): JsonResponse
    {
        return $this->shows($request->user(), fn (Builder $packages) => $packages->where('ecosystem', $ecosystem)->where('name', $name), trim((string) $request->query('version', '')));
    }

    /** Serve a repository as a private Composer package: "repository": "shop/api". */
    public function store(Request $request): JsonResponse
    {
        [$project, $repository] = explode('/', $request->validate(['repository' => ['required', 'string', 'regex:~^[^/]+/[^/]+$~']])['repository']);
        $found = Repository::whereIn('project_id', $request->user()->projects()->where('slug', $project)->select('projects.id'))->where('slug', $repository)->with('project')->first() ?? abort(404, 'There is no such repository.');

        return $this->one($request->user(), $this->desk->publish($found, $request->user()), 201);
    }

    /** What is about the package as a whole: each field is a decision of its own. */
    public function update(Request $request, int $package): JsonResponse
    {
        $package = $this->find($request->user(), $package);
        // All of them are looked at before any of them is done
        $request->validate(['status' => ['in:'.Package::ACTIVE.','.Package::BLOCKED], 'cooldown_days' => ['nullable', 'integer', 'min:0', 'max:'.Policy::LONGEST_COOLDOWN], 'gated' => ['boolean']]);

        if ($request->has('status')) {
            $this->desk->setStatus($package, $request->only('status'), $request->user());
        }

        if ($request->has('cooldown_days')) {
            $this->desk->setCooldown($package, ['days' => $request->input('cooldown_days')], $request->user());
        }

        if ($request->has('gated')) {
            $this->desk->setGate($package, $request->only('gated'), $request->user());
        }

        return $this->one($request->user(), $package);
    }

    public function destroy(Request $request, int $package): Response
    {
        $this->desk->remove($this->find($request->user(), $package), $request->user());

        return response()->noContent();
    }

    public function sync(Request $request, int $package): JsonResponse
    {
        $package = $this->find($request->user(), $package);
        $this->desk->sync($package, $request->user());

        return $this->one($request->user(), $package);
    }

    public function share(Request $request, int $package): JsonResponse
    {
        $package = $this->find($request->user(), $package);
        $this->desk->share($package, $request->user()->projects()->firstWhere('slug', $request->validate(['project' => ['required', 'string']])['project']), $request->user());

        return $this->one($request->user(), $package);
    }

    public function unshare(Request $request, int $package, string $shared): Response
    {
        $package = $this->find($request->user(), $package);
        $this->desk->unshare($package, $package->sharedWith()->where('slug', $shared)->firstOrFail(), $request->user());

        return response()->noContent();
    }

    public function decide(Request $request, int $package): JsonResponse
    {
        $package = $this->find($request->user(), $package);
        $this->desk->decide($package, $request->only('version', 'action', 'note'), $request->user());

        return $this->one($request->user(), $package);
    }

    public function rules(): JsonResponse
    {
        return $this->data(PackageView::rules());
    }

    /** The rules that are named; the others stay as they are. */
    public function setRules(Request $request): JsonResponse
    {
        $this->desk->setRules(array_intersect_key($request->all(), PackageView::rules()) + PackageView::rules(), $request->user());

        return $this->rules();
    }

    private function find(User $user, int $id): Package
    {
        return Package::query()->visibleTo($user)->findOrFail($id);
    }

    private function one(User $user, Package $package, int $status = 200): JsonResponse
    {
        return $this->shows($user, fn (Builder $packages) => $packages->whereKey($package->id))->setStatusCode($status);
    }

    /** @param  callable(Builder<Package>): Builder<Package>  $which */
    private function shows(User $user, callable $which, string $search = ''): JsonResponse
    {
        $package = $which(PackageView::withCounts(Package::query()->visibleTo($user)))->firstOrFail();
        [$versions, $total] = PackageView::versions($package, $search);

        return $this->data(self::linked(PackageView::detail($package)) + ['advisories' => PackageView::advisories($package), 'versions_known' => $total, 'versions' => $versions, 'events' => PackageView::events($package)]);
    }

    /**
     * @param  array<string, mixed>  $package
     * @return array<string, mixed>
     */
    private static function linked(array $package): array
    {
        return ['html_url' => url($package['url'])] + array_diff_key($package, ['url' => true]);
    }
}
