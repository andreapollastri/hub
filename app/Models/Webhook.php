<?php

namespace App\Models;

use App\Enums\AuditAction;
use App\Services\Audit\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An address Hub calls when a branch or a tag of the repository moves. The
 * secret signs what is sent; like the secrets of a pipeline it is encrypted
 * and never sent back.
 */
class Webhook extends Model
{
    /** The most a repository can have. */
    public const LIMIT = 20;

    protected $fillable = ['url', 'secret', 'branch'];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'delivered_at' => 'datetime',
            'status' => 'integer',
        ];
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
     * Add one, from the page of the repository and from the API alike, with
     * the fields WebhookRequest has checked.
     *
     * @param  array<string, mixed>  $data
     */
    public static function add(Repository $repository, User $user, array $data): self
    {
        $webhook = $repository->webhooks()->make($data);
        $webhook->created_by = $user->id;
        $webhook->save();
        app(AuditLog::class)->record(AuditAction::WebhookAdded, $user, $repository, $webhook->host());

        return $webhook;
    }

    public function remove(User $user): void
    {
        $this->delete();
        app(AuditLog::class)->record(AuditAction::WebhookRemoved, $user, $this->repository, $this->host());
    }

    /** Whether a push that moved this ref ("refs/heads/main") is for it. */
    public function wants(string $ref): bool
    {
        return $this->branch === null || $ref === 'refs/heads/'.$this->branch;
    }

    /** Where it goes, without the rest of the address: that can hold a key, and the security log holds none. */
    private function host(): string
    {
        return (string) parse_url($this->url, PHP_URL_HOST);
    }

    /**
     * How the last delivery went, or null when there was none.
     */
    public function delivered(): ?bool
    {
        return $this->delivered_at === null ? null : $this->error === null && $this->status >= 200 && $this->status < 300;
    }
}
