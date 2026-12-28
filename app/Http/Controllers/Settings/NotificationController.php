<?php

namespace App\Http\Controllers\Settings;

use App\Enums\NoticeTopic;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Support\Mail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class NotificationController extends Controller
{
    public function edit(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('settings/notifications', [
            'topics' => array_map(fn (array $topic) => $topic + ['on' => $user->hearsOf(NoticeTopic::from($topic['value']))], NoticeTopic::options()),
            'projects' => $user->projects()->orderBy('name')->get()->map(fn (Project $project) => [
                'id' => $project->id, 'name' => $project->name, 'on' => ! in_array($project->id, $user->notices['muted'] ?? [], true),
            ]),
            'email' => $user->email,
            'mail_works' => Mail::works(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'topics' => ['present', 'array'],
            'topics.*' => [Rule::enum(NoticeTopic::class)],
            'projects' => ['present', 'array'],
            'projects.*' => ['integer'],
        ]);

        $request->user()->forceFill(['notices' => [
            'topics' => collect(NoticeTopic::cases())->mapWithKeys(fn (NoticeTopic $topic) => [$topic->value => in_array($topic->value, $data['topics'], true)])->all(),
            // The quiet ones are kept, not the others: a project one joins later is not quiet
            'muted' => $request->user()->projects()->pluck('projects.id')->diff($data['projects'])->values()->all(),
        ]])->save();

        return to_route('notifications.edit');
    }
}
