<?php

namespace App\Models;

use App\Enums\ProjectRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What is allowed on the branches of a repository with a certain name. The
 * pattern is a name, with "*" for anything: "main", "release/*".
 */
class BranchRule extends Model
{
    public const NOBODY = 'nobody';

    /** From the least to the most, with what each of them lets in. */
    private const RANK = ['reporter' => 0, 'developer' => 1, 'maintainer' => 2, 'owner' => 3, self::NOBODY => 9];

    protected $fillable = ['pattern', 'push', 'merge', 'force', 'delete', 'approvals', 'pipeline', 'security'];

    protected $attributes = ['push' => 'maintainer', 'merge' => 'developer', 'force' => false, 'delete' => false, 'approvals' => 0, 'pipeline' => false, 'security' => false];

    protected function casts(): array
    {
        return ['force' => 'boolean', 'delete' => 'boolean', 'approvals' => 'integer', 'pipeline' => 'boolean', 'security' => 'boolean'];
    }

    /**
     * @return BelongsTo<Repository, $this>
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }

    public function covers(string $branch): bool
    {
        // The hook compares with "case" of the shell, where * takes slashes too: so does this
        return preg_match('~^'.str_replace('\*', '.*', preg_quote($this->pattern, '~')).'$~sD', $branch) === 1;
    }

    public function letsPush(ProjectRole $role): bool
    {
        return $role->canWrite() && self::RANK[$role->value] >= self::RANK[$this->push];
    }

    public function letsMerge(ProjectRole $role): bool
    {
        return $role->canWrite() && self::RANK[$role->value] >= self::RANK[$this->merge];
    }

    /** "only owners and maintainers push to it.", for the ones who are not let in. */
    public static function pushers(string $least): string
    {
        return $least === self::NOBODY ? 'nobody pushes to it.' : self::who($least).' push to it.';
    }

    /** The rule nobody wrote is the one of the branches Hub moves. */
    public function whoPushes(): string
    {
        return $this->exists ? self::pushers($this->push) : 'Hub keeps it for its deployments.';
    }

    public static function mergers(string $least): string
    {
        return $least === self::NOBODY ? 'nobody merges into it.' : self::who($least).' merge into it.';
    }

    private static function who(string $least): string
    {
        return $least === 'owner' ? 'only owners' : 'only owners and maintainers';
    }
}
