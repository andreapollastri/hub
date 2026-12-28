<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ties an account to the person a provider knows. The key is the id the
 * provider gives them, never the address: addresses change hands.
 */
class SsoIdentity extends Model
{
    protected $fillable = ['user_id', 'provider', 'subject', 'email', 'last_login_at'];

    protected function casts(): array
    {
        return ['last_login_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
