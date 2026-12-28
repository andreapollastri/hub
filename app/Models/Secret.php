<?php

namespace App\Models;

use App\Enums\AuditAction;
use App\Services\Audit\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Validator;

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

    /**
     * Add a secret, or give a new value to the one that has this name.
     *
     * @param  array<string, mixed>  $input  name, value
     */
    public static function put(Project $project, array $input, User $by): self
    {
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'regex:'.self::NAME_PATTERN, function (string $attribute, mixed $value, \Closure $fail) {
                if (self::isReservedName((string) $value)) {
                    $fail('This name is used by Hub or by the system. Choose another.');
                }
            }],
            'value' => ['required', 'string', 'max:16384'],
        ], [
            'name.regex' => 'Use capital letters, digits and underscores, starting with a letter: STRIPE_KEY.',
        ])->validate();

        $secret = $project->secrets()->firstOrNew(['name' => $data['name']]);
        $secret->value = $data['value'];
        $secret->updated_by = $by->id;
        $secret->save();
        app(AuditLog::class)->record(AuditAction::SecretSet, $by, $project, $secret->name);

        return $secret;
    }

    public function forget(User $by): void
    {
        $this->delete();
        app(AuditLog::class)->record(AuditAction::SecretDeleted, $by, $this->project, $this->name);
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
