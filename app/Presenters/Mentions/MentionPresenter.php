<?php

namespace App\Presenters\Mentions;

use App\Models\Comment;
use App\Models\Issue;
use App\Models\KnowledgePage;
use App\Models\Mention;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Support\Str;

class MentionPresenter
{
    /**
     * Row of the mentions page: who mentioned the account, on which
     * source, with a one-line preview of its text. The source is named
     * by its alias — comment, issue, knowledge_page — and by its title:
     * the issue of a comment, the issue itself, or the page.
     *
     * Null when the source vanished between its listing and this
     * presentation: a destroyed or trashed source has no row to show.
     *
     * @return array{id: string, type: string, sourceType: string, sourceId: string, sourceTitle: string, authorName: string, excerpt: string, readAt: string|null, createdAt: string|null}|null
     */
    public static function detail(Mention $mention): ?array
    {
        $source = $mention->source();

        if ($source === null) {
            return null;
        }

        // The issue of a comment, the issue itself, or the page.
        [$title, $body] = match (true) {
            $source instanceof Comment => [$source->issue->title, $source->body],
            $source instanceof Issue => [$source->title, $source->description ?? ''],
            default => [$source->title, $source->body],
        };

        return [
            'id' => $mention->id,
            'type' => $mention->type->value,
            'sourceType' => $source->getMorphClass(),
            'sourceId' => $source->getKey(),
            'sourceTitle' => $title,
            // The `??` reads its left side like isset(): an author that is
            // missing altogether reads as unknown, without a warning.
            'authorName' => self::authorOf($mention, $source)->name ?? 'Unknown',
            'excerpt' => self::excerpt($body),
            'readAt' => $mention->read_at?->toISOString(),
            'createdAt' => $mention->created_at?->toISOString(),
        ];
    }

    /**
     * Who wrote the mention: the author the row remembers — the editor
     * of the last save —, or, for a row without one, the author of the
     * source itself. Neither may exist: an issue created by nobody.
     */
    private static function authorOf(Mention $mention, Comment|Issue|KnowledgePage $source): ?User
    {
        $sourceAuthor = match (true) {
            $source instanceof Comment => $source->author,
            $source instanceof Issue => $source->creator,
            default => $source->lastEditor,
        };

        return $mention->author ?? $sourceAuthor;
    }

    /**
     * Compact autocomplete list of the comment editor: workspace members
     * then projects, each `{handle, name, type}`, trimmed to the
     * account's reachable perimeter (a guest only gets its roster).
     *
     * @return list<array{handle: string, name: string, type: string}>
     */
    public static function mentionables(Workspace $workspace, User $user): array
    {
        $scope = app(WorkspaceContext::class)->accessibleProjectIds($user);

        $projects = $workspace->projects()
            ->when($scope !== null, fn ($query) => $query->whereIn('id', $scope))
            ->get()
            ->filter(fn (Project $project): bool => self::hasUsableHandle($project->handle))
            ->sortBy(fn (Project $project) => mb_strtolower($project->name))
            ->values();

        $users = $scope === null
            ? $workspace->members()->get()
            : User::query()
                ->whereIn('id', ProjectMember::query()
                    ->whereIn('project_id', $projects->pluck('id'))
                    ->pluck('user_id'))
                ->get();

        $users = $users
            ->filter(fn (User $member): bool => self::hasUsableHandle($member->handle))
            ->sortBy(fn (User $member) => mb_strtolower($member->name))->values();

        return [
            ...$users->map(fn (User $member) => ['handle' => $member->handle, 'name' => $member->name, 'type' => 'user'])->all(),
            ...$projects->map(fn (Project $project) => ['handle' => $project->handle, 'name' => $project->name, 'type' => 'project'])->all(),
        ];
    }

    /**
     * A mentionable is only complete with an exploitable handle: rows
     * written while the generating events were bypassed (the demo seeder)
     * can carry a null or blank one. The client would crash matching
     * against null, so such entries never reach the autocomplete.
     */
    private static function hasUsableHandle(?string $handle): bool
    {
        return $handle !== null && trim($handle) !== '';
    }

    /**
     * One-line preview of a markdown text.
     *
     * A link reads as its label: the destination is plumbing, and a
     * taskr:// reference URI must never surface. One written bare, as
     * plain text, is dropped altogether.
     */
    private static function excerpt(string $body): string
    {
        $text = (string) preg_replace('/!?\[((?:\\\\.|[^\]\\\\])*)\]\([^)\s]*(?:\s+"[^"]*")?\)/', '$1', $body);
        $text = str_replace('\\]', ']', $text);
        $text = (string) preg_replace('~\S*taskr://\S*~i', '', $text);
        $text = (string) preg_replace('/[#*_`>~\[\]!]/u', '', $text);
        $text = (string) preg_replace('/\s+/u', ' ', trim($text));

        return Str::limit($text, 140);
    }
}
