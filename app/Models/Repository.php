<?php

namespace App\Models;

use App\Services\Deployments\Environments;
use App\Services\Git\GitRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class Repository extends Model
{
    /**
     * Slugs that would collide with routes under a project.
     */
    public const RESERVED_SLUGS = ['repositories', 'members', 'settings', 'secrets', 'new'];

    protected $fillable = ['name', 'slug', 'description', 'default_branch'];

    protected $attributes = ['refuse_secrets' => true];

    protected function casts(): array
    {
        return [
            'pushed_at' => 'datetime',
            'refuse_secrets' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Repository $repository) {
            $repository->storage_key ??= (string) Str::ulid();
        });
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return HasMany<PipelineRun, $this>
     */
    public function pipelineRuns(): HasMany
    {
        return $this->hasMany(PipelineRun::class);
    }

    /**
     * @return HasMany<SecurityFinding, $this>
     */
    public function securityFindings(): HasMany
    {
        return $this->hasMany(SecurityFinding::class);
    }

    /** The run with this number, or a 404. */
    public function pipelineRun(int $number): PipelineRun
    {
        return $this->pipelineRuns()->chaperone('repository')->where('number', $number)->with('user:id,name')->firstOrFail();
    }

    /**
     * @return HasMany<BranchRule, $this>
     */
    public function branchRules(): HasMany
    {
        return $this->hasMany(BranchRule::class)->orderBy('pattern');
    }

    /**
     * @return HasMany<PullRequest, $this>
     */
    public function pullRequests(): HasMany
    {
        return $this->hasMany(PullRequest::class);
    }

    /** The pull request with this number, or a 404. */
    public function pullRequest(int $number): PullRequest
    {
        return $this->pullRequests()->chaperone('repository')->where('number', $number)->firstOrFail();
    }

    public function htmlUrl(): string
    {
        return url('/projects/'.$this->fullName());
    }

    /**
     * @return HasMany<Environment, $this>
     */
    public function environments(): HasMany
    {
        return $this->hasMany(Environment::class)->orderBy('position')->orderBy('name');
    }

    /**
     * @return HasMany<Deployment, $this>
     */
    public function deployments(): HasMany
    {
        return $this->hasMany(Deployment::class);
    }

    /**
     * Its copy on GitHub.
     *
     * @return HasOne<GitMirror, $this>
     */
    public function mirror(): HasOne
    {
        return $this->hasOne(GitMirror::class);
    }

    /**
     * @return HasMany<DeployToken, $this>
     */
    public function deployTokens(): HasMany
    {
        return $this->hasMany(DeployToken::class);
    }

    /**
     * @return HasMany<Webhook, $this>
     */
    public function webhooks(): HasMany
    {
        return $this->hasMany(Webhook::class);
    }

    /**
     * @return HasMany<Package, $this>
     */
    public function packages(): HasMany
    {
        return $this->hasMany(Package::class);
    }

    /**
     * "acme-shop/shop-api": how the API and the webhooks name a repository.
     */
    public function fullName(): string
    {
        return $this->project->slug.'/'.$this->slug;
    }

    public function cloneUrl(): string
    {
        return url('/git/'.$this->fullName().'.git');
    }

    /**
     * Absolute path of the bare repository on disk. The path never contains
     * the project or repository name, so renames do not move anything.
     */
    public function storagePath(): string
    {
        $key = strtolower($this->storage_key);

        return rtrim(config('hub.repositories_path'), '/').'/'.substr($key, -2).'/'.$key.'.git';
    }

    /**
     * The branches people work on: without the ones Hub keeps for its deployments.
     *
     * @return list<string>
     */
    public function branches(): array
    {
        $branches = $this->git()->branches();

        return Environments::guard($this) === null ? $branches : array_values(array_filter($branches, fn (string $branch) => ! str_starts_with($branch, Environment::BRANCHES)));
    }

    public function git(): GitRepository
    {
        return new GitRepository($this->storagePath());
    }
}
