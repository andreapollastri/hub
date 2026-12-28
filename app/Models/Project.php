<?php

namespace App\Models;

use App\Enums\AuditAction;
use App\Enums\ProjectRole;
use App\Enums\ProjectStack;
use App\Events\MembershipChanged;
use App\Services\Audit\AuditLog;
use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory;

    protected $fillable = ['name', 'slug', 'description', 'stack'];

    protected function casts(): array
    {
        return [
            'stack' => ProjectStack::class,
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /** Under its name, or under one it had. */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        return $field === null ? FormerAddress::findProject((string) $value) : parent::resolveRouteBinding($value, $field);
    }

    /**
     * A repository under a project of a route. It may have been renamed, or
     * be in another project by now: App\Http\Middleware\CurrentAddress looks.
     */
    public function resolveChildRouteBinding($childType, $value, $field): ?Model
    {
        return $childType === 'repository'
            ? FormerAddress::findRepository((string) (request()->route()?->originalParameter('project') ?? $this->slug), (string) $value)
            : parent::resolveChildRouteBinding($childType, $value, $field);
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('role')->withTimestamps();
    }

    /**
     * @return HasMany<Repository, $this>
     */
    public function repositories(): HasMany
    {
        return $this->hasMany(Repository::class);
    }

    /**
     * @return BelongsToMany<Invitation, $this>
     */
    public function invitations(): BelongsToMany
    {
        return $this->belongsToMany(Invitation::class)->withPivot('role');
    }

    /**
     * @return HasMany<Package, $this>
     */
    public function packages(): HasMany
    {
        return $this->hasMany(Package::class);
    }

    /**
     * @return HasMany<Secret, $this>
     */
    public function secrets(): HasMany
    {
        return $this->hasMany(Secret::class);
    }

    /**
     * The role a user holds in this project, or null when they are not a member.
     */
    public function roleOf(?User $user): ?ProjectRole
    {
        if ($user === null || ($user->onlyProject !== null && $user->onlyProject !== $this->id)) {
            return null;
        }

        $role = $this->members()->where('users.id', $user->id)->value('project_user.role');

        return $role === null ? null : ProjectRole::from($role);
    }

    /**
     * What a new project needs, from the browser and from the API.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:200'],
            'stack' => ['required', Rule::enum(ProjectStack::class)],
        ];
    }

    /**
     * A new project, owned by the person who makes it.
     *
     * @param  array<string, mixed>  $data  what rules() let through
     */
    public static function start(User $owner, array $data): self
    {
        $project = self::create($data + ['slug' => self::uniqueSlug($data['name'])]);
        FormerAddress::forget($project->slug);
        $project->members()->attach($owner, ['role' => ProjectRole::Owner->value]);
        app(AuditLog::class)->record(AuditAction::ProjectCreated, $owner, $project);

        return $project;
    }

    public function addMember(User $user, ProjectRole $role): void
    {
        $before = $this->roleOf($user);
        $this->members()->syncWithoutDetaching([$user->id => ['role' => $role->value]]);

        if ($before !== $role) {
            app(AuditLog::class)->record($before === null ? AuditAction::MemberAdded : AuditAction::MemberRoleChanged, auth()->user(), $this,
                $user->name.': '.($before === null ? '' : $before->value.' → ').$role->value, person: $user);
            rescue(fn () => MembershipChanged::dispatch($this, $user, $before, $role, auth()->user()));
        }
    }

    /**
     * A slug derived from the name that no other project uses yet.
     */
    public static function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'project';
        $slug = $base;

        for ($n = 2; self::where('slug', $slug)->exists(); $n++) {
            $slug = $base.'-'.$n;
        }

        return $slug;
    }
}
