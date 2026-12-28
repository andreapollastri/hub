<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A value a project keeps for its pipelines: an API key, a licence, a
 * password. It is encrypted with the application key and is never sent to
 * a browser: it can be replaced or deleted, not read back.
 */
class Secret extends Model
{
    /**
     * The name is the environment variable a job gets.
     */
    public const NAME_PATTERN = '/^[A-Z][A-Z0-9_]{0,63}$/';

    /**
     * Names a job already uses for something else.
     */
    public const RESERVED_PREFIXES = ['HUB_', 'DOCKER_'];

    public const RESERVED_NAMES = ['CI', 'HOME', 'PATH', 'USER', 'SHELL', 'PWD'];

    protected $fillable = ['name', 'value'];

    protected $hidden = ['value'];

    protected function casts(): array
    {
        return [
            'value' => 'encrypted',
        ];
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public static function isReservedName(string $name): bool
    {
        if (in_array($name, self::RESERVED_NAMES, true)) {
            return true;
        }

        foreach (self::RESERVED_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
