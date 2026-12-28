<?php

namespace App\Services\Notices;

use App\Enums\NoticeTopic;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * What a person wants emails about, and from which of their projects.
 */
final class Choices
{
    /**
     * @return array{topics: list<array{value: string, label: string, description: string, on: bool}>, projects: list<array{id: int, slug: string, name: string, on: bool}>}
     */
    public static function of(User $user): array
    {
        return [
            'topics' => array_map(fn (array $topic) => $topic + ['on' => $user->hearsOf(NoticeTopic::from($topic['value']))], NoticeTopic::options()),
            'projects' => $user->projects()->orderBy('name')->get()->map(fn (Project $project) => [
                'id' => $project->id, 'slug' => $project->slug, 'name' => $project->name, 'on' => ! in_array($project->id, $user->notices['muted'] ?? [], true),
            ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input  topics and projects (ids): the ones that are on
     */
    public static function save(User $user, array $input): void
    {
        $data = Validator::make($input, [
            'topics' => ['present', 'array'],
            'topics.*' => [Rule::enum(NoticeTopic::class)],
            'projects' => ['present', 'array'],
            'projects.*' => ['integer'],
        ])->validate();

        $user->forceFill(['notices' => [
            'topics' => collect(NoticeTopic::cases())->mapWithKeys(fn (NoticeTopic $topic) => [$topic->value => in_array($topic->value, $data['topics'], true)])->all(),
            // The quiet ones are kept, not the others: a project one joins later is not quiet
            'muted' => $user->projects()->pluck('projects.id')->diff($data['projects'])->values()->all(),
        ]])->save();
    }
}
