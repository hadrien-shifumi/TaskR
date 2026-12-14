<?php

namespace App\Actions\Mentions;

use App\Models\Comment;
use App\Models\Issue;
use App\Models\KnowledgePage;
use App\Models\Mention;
use App\Models\Scopes\WorkspaceScope;
use App\Models\User;
use App\Support\MentionParser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Keeps the mention rows of a source — a comment, an issue description
 * or a knowledge page — in step with its text.
 */
class SyncMentions
{
    use AsObject;

    /**
     * Recompute the mention rows of a source from its current text: the
     * previous rows are dropped, then the resolved targets are recreated
     * — editing a text replaces its mentions instead of stacking them.
     *
     * The tenant comes from the source, never from the request context,
     * so the rows always land on the source's workspace, whatever context
     * a run carries. Without an author — a trusted internal write — the
     * source's own author stands in, and nobody is excluded.
     */
    public function handle(Comment|Issue|KnowledgePage $source, ?User $author = null): void
    {
        self::rowsOf($source)->delete();

        if ($source instanceof Comment) {
            // A comment carries no tenant column: its issue does.
            $issue = $source->issue()->withoutGlobalScope(WorkspaceScope::class)->firstOrFail();
            $workspace = $issue->workspace()->firstOrFail();
            $body = $source->body;
            $projectId = $issue->project_id;
        } else {
            $workspace = $source->workspace()->firstOrFail();
            $body = $source instanceof Issue ? ($source->description ?? '') : $source->body;
            $projectId = $source->project_id;
        }

        $author ??= match (true) {
            $source instanceof Comment => $source->author,
            $source instanceof Issue => $source->creator,
            default => $source->lastEditor,
        };

        $targets = MentionParser::resolve($workspace, $author, $body, $projectId);

        $source->mentions()->createMany(array_map(static fn (array $target): array => [
            'workspace_id' => $workspace->getKey(),
            'author_id' => $author?->getKey(),
            'user_id' => $target['user']->getKey(),
            'type' => $target['type'],
            'project_id' => $target['projectId'],
        ], $targets));
    }

    /**
     * Drop every mention row a source is about to take away: no foreign
     * key follows a polymorphic pair. An issue takes the rows of its
     * comments with it, as the former cascade did.
     */
    public static function forget(Comment|Issue|KnowledgePage $source): void
    {
        $rows = self::rowsOf($source);

        if ($source instanceof Issue) {
            $rows->orWhere(function (Builder $query) use ($source): void {
                $query->where('mentionable_type', Relation::getMorphAlias(Comment::class))
                    ->whereIn('mentionable_id', $source->comments()->select('comments.id'));
            });
        }

        $rows->delete();
    }

    /**
     * The mention rows of a source, and only its own.
     *
     * Addressed by the source pair, outside the workspace scope: the
     * rows belong to that source and to no other tenant, and a scheduled
     * purge runs with no workspace bound to the context.
     *
     * @return Builder<covariant Mention>
     */
    private static function rowsOf(Comment|Issue|KnowledgePage $source): Builder
    {
        return Mention::withoutWorkspaceScope()
            ->where('mentionable_type', $source->getMorphClass())
            ->where('mentionable_id', $source->getKey());
    }
}
