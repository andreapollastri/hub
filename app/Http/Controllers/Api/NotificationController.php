<?php

namespace App\Http\Controllers\Api;

use App\Services\Notices\Choices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What the person gets emails about. */
class NotificationController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return $this->data(Choices::of($request->user()));
    }

    /** The topics and the projects that are on, by their value and their id. What is not named stays as it is. */
    public function update(Request $request): JsonResponse
    {
        $now = Choices::of($request->user());
        Choices::save($request->user(), $request->only('topics', 'projects') + [
            'topics' => array_column(array_filter($now['topics'], fn (array $topic) => $topic['on']), 'value'),
            'projects' => array_column(array_filter($now['projects'], fn (array $project) => $project['on']), 'id'),
        ]);

        return $this->show($request);
    }
}
