<?php

namespace App\Models;

use App\Enums\AuditAction;
use App\Services\Audit\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * An address Hub tells about the pushes to a repository, with a request
 * signed with the secret of the webhook. The secret is encrypted with the
 * application key and is never shown again, like the ones of the pipelines.
 *
 * @property int $id
 * @property string $url
 * @property string $secret
 * @property string|null $branch
 */
class Webhook extends Model
{
    /** The most webhooks one repository may have: a push calls them all. */
    public const MAX_PER_REPOSITORY = 10;

    protected $fillable = ['url', 'secret', 'branch'];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'last_delivered_at' => 'datetime',
        ];
    }

    /**
     * A new webhook, from the page of the repository and from the API alike.
     * Whoever calls it has already checked the role of the person.
     *
     * @param  array<string, mixed>  $input  url, secret, branch
     */
    public static function register(Repository $repository, User $user, array $input): self
    {
        $data = Validator::make($input, [
            'url' => ['required', 'string', 'max:500', 'url:http,https'],
            'secret' => ['required', 'string', 'min:16', 'max:255'],
            'branch' => ['nullable', 'string', 'max:200'],
        ])->validate();

        if ($repository->webhooks()->count() >= self::MAX_PER_REPOSITORY) {
            throw ValidationException::withMessages(['url' => 'A repository can have '.self::MAX_PER_REPOSITORY.' webhooks at most.']);
        }

        $webhook = $repository->webhooks()->make($data);
        $webhook->createdBy()->associate($user);
        $webhook->save();
        app(AuditLog::class)->record(AuditAction::WebhookAdded, $user, $repository, $webhook->host());

        return $webhook;
    }

    /** Where it goes, without the rest of the address: that can hold a key, and the security log holds none. */
    private function host(): string
    {
        return (string) parse_url($this->url, PHP_URL_HOST);
    }

    public function remove(User $user): void
    {
        $this->delete();
        app(AuditLog::class)->record(AuditAction::WebhookRemoved, $user, $this->repository, $this->host());
    }

    /**
     * @return BelongsTo<Repository, $this>
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Whether a push that moved this ref ("refs/heads/main") is for it.
     */
    public function wants(string $ref): bool
    {
        return $this->branch === null || $ref === 'refs/heads/'.$this->branch;
    }
}
