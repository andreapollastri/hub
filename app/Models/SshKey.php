<?php

namespace App\Models;

use App\Services\Ssh\PublicKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A public key of a person, for Git over SSH. It says who they are, so a key
 * belongs to one account only.
 */
class SshKey extends Model
{
    protected $fillable = ['name', 'type', 'public_key', 'fingerprint'];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function findByKey(string $type, string $data): ?self
    {
        return self::where('fingerprint', PublicKey::fingerprintOf($data))->where('type', $type)->whereRelation('user', 'suspended_at', null)->first();
    }

    /**
     * The line sshd reads: this key may run one command, the one that knows
     * whose it is, and nothing else.
     */
    public function authorizedKey(): string
    {
        return 'command="'.config('hub.ssh.command').' '.$this->id.'",restrict '.$this->type.' '.$this->public_key;
    }

    /**
     * Note that it was used, once a minute at most.
     */
    public function touchLastUsed(): void
    {
        if ($this->last_used_at === null || $this->last_used_at->lt(now()->subMinute())) {
            $this->forceFill(['last_used_at' => now()])->save();
            $this->user->touchLastActive();
        }
    }
}
