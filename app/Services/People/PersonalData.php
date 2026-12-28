<?php

namespace App\Services\People;

use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\PipelineRun;
use App\Models\PullRequest;
use App\Models\PullRequestComment;
use App\Models\PullRequestReview;
use App\Models\SecurityFinding;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * What Hub knows about a person: all of it in one file, for a request of
 * access, and out of the security log, for a request of erasure. The commits
 * are not here: they are in the repositories, as in every Git history.
 */
final class PersonalData
{
    public const ERASED = 'Deleted account';

    /**
     * @return array<string, mixed>
     */
    public function of(User $user): array
    {
        return [
            'exported_at' => now()->toIso8601ZuluString(),
            'hub' => (string) config('app.url'),
            'account' => [
                'name' => $user->name,
                'email' => $user->email,
                'administrator' => $user->isAdmin(),
                'created_at' => $user->created_at?->toIso8601ZuluString(),
                'last_active_at' => $user->last_active_at?->toIso8601ZuluString(),
                'suspended_at' => $user->suspended_at?->toIso8601ZuluString(),
                'notifications' => $user->notices,
                'two_factor_since' => $user->two_factor_confirmed_at?->toIso8601ZuluString(),
            ],
            'single_sign_on' => $user->ssoIdentities()->orderBy('provider')->get()->map(fn ($identity) => ['provider' => $identity->provider, 'id_there' => $identity->subject, 'email' => $identity->email, 'since' => $identity->created_at?->toIso8601ZuluString(), 'last_used_at' => $identity->last_login_at?->toIso8601ZuluString()])->all(),
            'projects' => $user->projects()->orderBy('slug')->get()->map(fn ($project) => ['project' => $project->slug, 'role' => $project->pivot->role, 'since' => $project->pivot->created_at?->toIso8601ZuluString()])->all(),
            'sessions' => config('session.driver') === 'database'
                ? DB::table((string) config('session.table', 'sessions'))->where('user_id', $user->id)->get()->map(fn (object $row) => ['ip' => $row->ip_address, 'browser' => $row->user_agent, 'last_active_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $row->last_activity)])->all()
                : [],
            'access_tokens' => $user->accessTokens()->with('project:id,slug')->get()->map(fn ($token) => ['name' => $token->name, 'level' => $token->access->value, 'project' => $token->project?->slug, 'packages' => $token->packages, 'created_at' => $token->created_at?->toIso8601ZuluString(), 'last_used_at' => $token->last_used_at?->toIso8601ZuluString(), 'expires_at' => $token->expires_at?->toIso8601ZuluString()])->all(),
            'ssh_keys' => $user->sshKeys()->get()->map(fn ($key) => ['name' => $key->name, 'fingerprint' => $key->fingerprint, 'public_key' => $key->type.' '.$key->public_key, 'created_at' => $key->created_at?->toIso8601ZuluString(), 'last_used_at' => $key->last_used_at?->toIso8601ZuluString()])->all(),
            'passkeys' => $user->passkeys()->get()->map(fn ($key) => ['name' => $key->name, 'created_at' => $key->created_at?->toIso8601ZuluString(), 'last_used_at' => $key->last_used_at?->toIso8601ZuluString()])->all(),
            'pipelines' => PipelineRun::with('repository.project:id,slug')->where('user_id', $user->id)->orderBy('id')->get()->map(fn (PipelineRun $run) => ['repository' => $run->repository->fullName(), 'number' => $run->number, 'created_at' => $run->created_at?->toIso8601ZuluString()])->all(),
            'pull_requests' => PullRequest::with('repository.project:id,slug')->where('user_id', $user->id)->orderBy('id')->get()->map(fn (PullRequest $pull) => ['repository' => $pull->repository->fullName(), 'number' => $pull->number, 'title' => $pull->title, 'description' => $pull->description, 'created_at' => $pull->created_at?->toIso8601ZuluString()])->all(),
            'reviews' => PullRequestReview::with('pullRequest.repository.project:id,slug')->where('user_id', $user->id)->orderBy('id')->get()->map(fn (PullRequestReview $review) => ['pull_request' => $review->pullRequest->repository->fullName().'#'.$review->pullRequest->number, 'verdict' => $review->verdict, 'body' => $review->body, 'created_at' => $review->created_at?->toIso8601ZuluString()])->all(),
            'comments' => PullRequestComment::with('pullRequest.repository.project:id,slug')->where('user_id', $user->id)->orderBy('id')->get()->map(fn (PullRequestComment $comment) => ['pull_request' => $comment->pullRequest->repository->fullName().'#'.$comment->pullRequest->number, 'body' => $comment->body, 'created_at' => $comment->created_at?->toIso8601ZuluString()])->all(),
            'findings_decided' => SecurityFinding::with('repository.project:id,slug')->where('decided_by', $user->id)->orderBy('id')->get()->map(fn (SecurityFinding $finding) => ['repository' => $finding->repository->fullName(), 'finding' => $finding->title, 'note' => $finding->note, 'at' => $finding->decided_at?->toIso8601ZuluString()])->all(),
            'deployments' => Deployment::with(['repository.project:id,slug', 'environment:id,name'])->where('user_id', $user->id)->orWhere('decided_by', $user->id)->orderBy('id')->get()->map(fn (Deployment $deployment) => ['repository' => $deployment->repository->fullName(), 'number' => $deployment->number, 'environment' => $deployment->environment->name, 'asked' => $deployment->user_id === $user->id, 'decided' => $deployment->decided_by === $user->id, 'note' => $deployment->decided_by === $user->id ? $deployment->note : null, 'created_at' => $deployment->created_at?->toIso8601ZuluString()])->all(),
            'security_log' => AuditEvent::where('user_id', $user->id)->orWhere('person_id', $user->id)->orderBy('id')->get()->map(fn (AuditEvent $event) => [
                'time' => $event->created_at->toIso8601ZuluString(), 'action' => $event->action->value, 'by' => $event->actor, 'on' => $event->about, 'subject' => $event->subject, 'door' => $event->door, 'ip' => $event->ip, 'program' => $event->agent,
            ])->all(),
        ];
    }

    /** The lines of the security log stay, and stop saying who. */
    public function erase(User $user): void
    {
        AuditEvent::where('user_id', $user->id)->update(['actor' => self::ERASED, 'ip' => null, 'agent' => null]);

        // Their name and address can be in the lines of others: "Sara: developer", "sara@example.com"
        foreach (array_filter([$user->email, $user->name], fn (string $word) => mb_strlen($word) > 2) as $word) {
            AuditEvent::where('subject', 'like', '%'.$word.'%')->eachById(
                fn (AuditEvent $event) => AuditEvent::whereKey($event->id)->update(['subject' => str_ireplace($word, self::ERASED, (string) $event->subject)]),
            );
        }
    }
}
