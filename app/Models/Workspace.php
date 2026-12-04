<?php

namespace App\Models;

use App\Enums\WorkspaceRole;
use Database\Factories\WorkspaceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class Workspace extends BaseModel
{
    /** @use HasFactory<WorkspaceFactory> */
    use HasFactory;

    /**
     * Statuses are read on every issues surface and written through the
     * four owner paths only (create, update, delete, reorder — the
     * reorder flushes explicitly, its bulk update bypasses model events).
     */
    public const STATUSES_CACHE_TTL = 3600;

    protected $fillable = ['name', 'parents_as_containers'];

    protected $casts = [
        'parents_as_containers' => 'boolean',
    ];

    /**
     * Per-instance memo of the membership roles resolved on this workspace.
     * A request resolves the acting user's role many times (authorization,
     * Inertia shares, scoping): the first lookup is cached per user for the
     * lifetime of the instance. Instances are per-request (the context
     * singleton is reset by ResolveCurrentWorkspace), so the memo never
     * outlives the request that populated it.
     *
     * @var array<int|string, ?WorkspaceRole>
     */
    protected array $membershipRoles = [];

    /**
     * @return HasMany<Membership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * @return BelongsToMany<User, $this, Membership>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'memberships')
            ->withPivot('role')
            ->using(Membership::class)
            ->withTimestamps();
    }

    /**
     * @return HasMany<Status, $this>
     */
    public function statuses(): HasMany
    {
        return $this->hasMany(Status::class)->orderBy('position');
    }

    /**
     * Workspace statuses from the per-workspace cache. Ordered by position,
     * exactly like the relation. Every write path flushes the cache (see
     * StatusObserver and ReorderStatuses).
     *
     * The cache holds plain attribute rows, never Eloquent objects: Laravel's
     * hardened stores unserialize with allowed_classes disabled by default
     * (cache.serializable_classes = false), which would degrade any cached
     * model into an __PHP_Incomplete_Class. The rows are re-hydrated into
     * real Status models — casts included — without touching the database.
     *
     * @return Collection<int, Status>
     */
    public function cachedStatuses()
    {
        $rows = Cache::remember(
            self::statusesCacheKey($this->getKey()),
            self::STATUSES_CACHE_TTL,
            fn () => $this->statuses()
                ->get()
                ->map(fn (Status $status) => $status->getAttributes())
                ->all(),
        );

        return Status::hydrate($rows);
    }

    /**
     * Versioned cache key: the v2 suffix discards pre-hardening entries that
     * stored serialized model objects and would fail to unserialize.
     */
    public static function statusesCacheKey(string $workspaceId): string
    {
        return "ws:{$workspaceId}:statuses:v2";
    }

    public static function flushStatusesCache(string $workspaceId): void
    {
        Cache::forget(self::statusesCacheKey($workspaceId));
    }

    /**
     * @return HasMany<Invitation, $this>
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(Invitation::class);
    }

    /**
     * @return HasMany<Project, $this>
     */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /**
     * @return HasMany<Label, $this>
     */
    public function labels(): HasMany
    {
        return $this->hasMany(Label::class);
    }

    /**
     * @return HasMany<Issue, $this>
     */
    public function issues(): HasMany
    {
        return $this->hasMany(Issue::class);
    }

    /**
     * @return HasMany<IssueTemplate, $this>
     */
    public function issueTemplates(): HasMany
    {
        return $this->hasMany(IssueTemplate::class)->orderBy('name');
    }

    /**
     * @return HasMany<SavedView, $this>
     */
    public function savedViews(): HasMany
    {
        return $this->hasMany(SavedView::class)->orderBy('name');
    }

    /**
     * The workspace's own embeddings provider (knowledge base semantic
     * search). Null when the workspace follows the instance's global
     * configuration. The relation is workspace-scoped like every
     * scoped query — consumers resolving outside a tenant context read
     * it through WorkspaceEmbeddingSetting::withoutWorkspaceScope()
     * keyed by workspace id.
     *
     * @return HasOne<WorkspaceEmbeddingSetting, $this>
     */
    public function embeddingSettings(): HasOne
    {
        return $this->hasOne(WorkspaceEmbeddingSetting::class);
    }

    public function hasMember(User $user): bool
    {
        return $this->membershipRole($user) !== null;
    }

    public function roleOf(User $user): ?WorkspaceRole
    {
        return $this->membershipRole($user);
    }

    public function hasOwner(User $user): bool
    {
        return $this->membershipRole($user) === WorkspaceRole::Owner;
    }

    public function isGuest(User $user): bool
    {
        return $this->membershipRole($user) === WorkspaceRole::Guest;
    }

    /**
     * Forget the memoized membership roles (all users, or one). Membership
     * writes that need a fresh read on the same instance within a single
     * request call this after mutating the memberships table.
     */
    public function flushMembershipRoleCache(?User $user = null): void
    {
        if ($user === null) {
            $this->membershipRoles = [];

            return;
        }

        unset($this->membershipRoles[$user->getKey()]);
    }

    private function membershipRole(User $user): ?WorkspaceRole
    {
        $key = $user->getKey();

        if (! array_key_exists($key, $this->membershipRoles)) {
            $this->membershipRoles[$key] = $this->memberships()
                ->where('user_id', $key)
                ->first()
                ?->role;
        }

        return $this->membershipRoles[$key];
    }
}
