<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\InstanceMode;
use App\Mail\ResetPasswordMail;
use App\Support\HandleGenerator;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password', 'locale', 'handle', 'current_workspace_id'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected static function booted(): void
    {
        // Handles drive @mentions: derived from the name on first create
        // (an explicit value wins), collisions get a -2, -3… suffix.
        static::creating(function (User $user): void {
            if ($user->handle === null) {
                $user->handle = HandleGenerator::forUser($user->name);
            }
        });
    }

    /**
     * @return HasMany<Membership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * Projects where the user is in the roster (with role pivot).
     *
     * @return BelongsToMany<Project, $this, ProjectMember>
     */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'project_members')
            ->withPivot('role')
            ->using(ProjectMember::class)
            ->withTimestamps();
    }

    /**
     * Per-account digest settings — one row at most, created on first save.
     *
     * @return HasOne<NotificationPreference, $this>
     */
    public function notificationPreference(): HasOne
    {
        return $this->hasOne(NotificationPreference::class);
    }

    /**
     * The workspace the account last activated in the web UI. Background
     * jobs read it to know which workspace the account is working in.
     *
     * @return BelongsTo<Workspace, $this>
     */
    public function currentWorkspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class, 'current_workspace_id');
    }

    /**
     * Password reset links use the TaskR reset mail (style and copy of the
     * other transactional e-mails) instead of the framework default.
     */
    public function sendPasswordResetNotification($token): void
    {
        Mail::to($this->email)->locale($this->locale)->send(new ResetPasswordMail($this, $token));
    }

    /**
     * Instance administrator: a level above the workspaces. On a private
     * instance, only administrators may create workspaces. The role grants
     * no access to the workspaces the account is not a member of.
     */
    public function isInstanceAdmin(): bool
    {
        return $this->is_instance_admin === true;
    }

    /**
     * Whether the account may create a workspace on this instance: every
     * account on a public one, instance administrators only on a private
     * one. Enforced at the entry points (web, agents), never in the domain
     * rule — fixtures and the first account's bootstrap workspace create
     * workspaces directly.
     */
    public function canCreateWorkspace(): bool
    {
        return $this->isInstanceAdmin() || ! InstanceMode::current()->isPrivate();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_instance_admin' => 'boolean',
        ];
    }
}
