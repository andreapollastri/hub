<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller as BaseController;
use App\Models\Project;
use App\Models\User;
use App\Services\People\Invitations;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

abstract class Controller extends BaseController
{
    /** What a list holds when nobody asks for pages: everything, on nearly every server. */
    protected const ALL = 1000;

    /** What holds a time, besides every name that ends with "_at". */
    private const TIMES = ['at', 'until', 'date', 'failing_since'];

    /** Members know a project, and so do administrators: they look after it without reading its code. */
    protected function knowsProject(Request $request, Project $project): void
    {
        $request->user()->isAdmin() ? $this->ownsProject($request, $project) : $this->projectRole($request, $project);
    }

    /** Items in a page of a list: ?per_page=, 100 at most. */
    protected function perPage(Request $request, int $default = 50): int
    {
        return $request->validate(['per_page' => ['integer', 'min:1', 'max:100']])['per_page'] ?? $default;
    }

    /** @param  iterable<mixed>  $data */
    protected function data(iterable $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => self::shown($data)], $status);
    }

    /**
     * A page of a list that no resource describes.
     *
     * @param  Paginator<int, mixed>  $page
     * @param  callable(mixed): array<string, mixed>  $present
     */
    protected function page(Paginator $page, callable $present): AnonymousResourceCollection
    {
        return JsonResource::collection($page->withQueryString()->through(fn (mixed $item) => self::shown($present($item))));
    }

    /**
     * What the pages show, for a program: times as text, and no HTML.
     *
     * @param  iterable<mixed>  $data
     * @return array<mixed>
     */
    protected static function shown(iterable $data): array
    {
        $shown = [];

        foreach ($data instanceof Arrayable ? $data->toArray() : $data as $key => $value) {
            if (is_string($key) && str_ends_with($key, '_html')) {
                continue;
            }

            $time = is_string($key) && is_int($value) && (in_array($key, self::TIMES, true) || str_ends_with($key, '_at'));
            $shown[$key] = $time ? gmdate('Y-m-d\TH:i:s\Z', $value) : (is_iterable($value) ? self::shown($value) : $value);
        }

        return $shown;
    }

    /**
     * Somebody who was brought in: the person, or the link for who has no
     * account yet. The link is shown this once.
     *
     * @param  array{person: User|null, link: string|null, mailed: bool}  $result  from Invitations
     *
     * @see Invitations::bring()
     */
    protected function brought(array $result, string $email): JsonResponse
    {
        return $this->data([
            'person' => $result['person']?->only('id', 'name', 'email'),
            'invitation' => $result['person'] !== null ? null : ['email' => $email, 'link' => $result['link'], 'mailed' => $result['mailed']],
        ], 201);
    }
}
