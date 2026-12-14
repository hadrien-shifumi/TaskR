<?php

namespace App\Models;

use App\Enums\MentionType;
use App\Models\Concerns\BelongsToWorkspace;
use App\Support\WorkspaceContext;
use Database\Factories\MentionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One notification row: a recipient mentioned by an author on a source —
 * a comment, an issue description or a knowledge page.
 *
 * The source is polymorphic, stored under its short alias (comment,
 * issue, knowledge_page — the morph map of AppServiceProvider). The
 * tenant is the source's workspace, written by SyncMentions and never
 * read from the request context.
 */
class Mention extends BaseModel
{
    use BelongsToWorkspace;

    /** @use HasFactory<MentionFactory> */
    use HasFactory;

    protected $fillable = ['workspace_id', 'mentionable_type', 'mentionable_id', 'author_id', 'user_id', 'type', 'project_id', 'read_at'];

    protected $casts = [
        'type' => MentionType::class,
        'read_at' => 'datetime',
    ];

    /**
     * The source, whatever its type: read it through source(), which
     * tells the three apart.
     *
     * @return MorphTo<Model, $this>
     */
    public function mentionable(): MorphTo
    {
        return $this->morphTo('mentionable');
    }

    /**
     * Who wrote the mention: the comment author, the editor of the issue
     * description or of the page. Null for an internal write without an
     * actor.
     *
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /**
     * The notified account.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The project of a project mention.
     *
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * The source the mention was written on, or null once the source is
     * unreachable: destroyed, or a page sitting in the trash — the morph
     * relation keeps the soft-delete scope of the pages.
     */
    public function source(): Comment|Issue|KnowledgePage|null
    {
        $source = $this->mentionable;

        if ($source instanceof Comment || $source instanceof Issue || $source instanceof KnowledgePage) {
            return $source;
        }

        return null;
    }

    /**
     * Mentions of one account within its reachable perimeter. The
     * workspace filter comes from the global WorkspaceScope; then every
     * source must still stand and be reachable: a comment or an issue
     * through its issue's project, a page through its project — or, when
     * transverse, through the full-member surfaces a workspace guest
     * never sees.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForAccount(Builder $query, User $user): Builder
    {
        $query->where('user_id', $user->getKey());

        $context = app(WorkspaceContext::class);
        $scope = $context->accessibleProjectIds($user);

        if ($scope === null) {
            // Unrestricted — the workspace owner: every source of the
            // workspace qualifies, as long as it still stands.
            return $query->whereHasMorph('mentionable', [Comment::class, Issue::class, KnowledgePage::class]);
        }

        $seesTransverse = $context->seesTransverseKnowledgePages($user);

        // A comment or an issue through its issue's project — or a page
        // through its project, or transverse for a full member.
        return $query->where(function (Builder $query) use ($scope, $seesTransverse): void {
            $query->whereHasMorph('mentionable', [Comment::class, Issue::class], function (Builder $source, string $type) use ($scope): void {
                // A comment carries no project: its issue does.
                if ($type === Comment::class) {
                    $source->whereHas('issue', fn (Builder $issue) => $issue->whereIn('issues.project_id', $scope));

                    return;
                }

                $source->whereIn('issues.project_id', $scope);
            })->orWhereHasMorph('mentionable', [KnowledgePage::class], function (Builder $page) use ($scope, $seesTransverse): void {
                $page->whereIn('knowledge_pages.project_id', $scope);

                if ($seesTransverse) {
                    $page->orWhereNull('knowledge_pages.project_id');
                }
            });
        });
    }
}
