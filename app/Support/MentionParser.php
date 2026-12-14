<?php

namespace App\Support;

use App\Enums\MentionType;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;

/**
 * Parses and resolves the @handle mentions of a stored body.
 *
 * Two syntaxes are read as one: the structured references the editors
 * write — `[@Name](taskr://user/<handle>)` and
 * `[@Project](taskr://project/<handle>)`, the grammar of TaskrReference —
 * and the bare `@handle` typed by hand or by an agent. A lookbehind keeps
 * emails (foo@bar.com) out, code is never a mention, and the issue and
 * knowledge references are not mentions either. A bare handle names a
 * member first, a project otherwise; a structured link says which one.
 *
 * Resolution happens against one workspace: user handles among its
 * members, project handles among the projects the author can access. A
 * project mention is exploded into one target per project member; the
 * author never targets themselves, and every recipient must be able to
 * reach the source — its project, or, for a transverse knowledge page,
 * the full-member surfaces of the workspace.
 */
class MentionParser
{
    public const HANDLE_PATTERN = '/(?<![\w@])@([a-z0-9][a-z0-9_-]{1,31})/i';

    /** Full-match shape of a handle as stored behind the @ (and in taskr://user/<handle>). */
    public const HANDLE_VALID_PATTERN = '/^[a-z0-9][a-z0-9_-]{1,31}$/i';

    /**
     * A fenced code block: a line opening with a ``` or ~~~ fence, up to
     * the closing fence of the same character, or to the end of the body
     * when it is never closed.
     */
    private const CODE_BLOCK_PATTERN = '/^[ \t]{0,3}(?P<mark>`|~)(?P=mark){2,}[^\n]*(?:\n|$)(?:.*?(?:^[ \t]{0,3}(?P=mark){3,}[ \t]*(?:\n|$)|\z))/ms';

    /** An inline code span: a backtick string closed by a backtick string of the same length. */
    private const CODE_SPAN_PATTERN = '/(`+).+?(?<!`)\1(?!`)/s';

    /** A markdown link whose destination is a taskr:// reference; the label may escape its brackets. */
    private const REFERENCE_LINK_PATTERN = '/\[(?:\\\\.|[^\]\\\\])*\]\((taskr:\/\/[^)\s]+)\)/i';

    /**
     * Whether the string is a well-formed handle, without the leading @.
     */
    public static function isValidHandle(string $handle): bool
    {
        return preg_match(self::HANDLE_VALID_PATTERN, $handle) === 1;
    }

    /**
     * Distinct handles, lowercased, in order of first appearance, from
     * either syntax.
     *
     * @return list<string>
     */
    public static function extractHandles(string $markdown): array
    {
        $handles = array_column(self::extractReferences($markdown), 'handle');

        return array_values(array_unique($handles));
    }

    /**
     * Every mention reference of a body, in order of appearance: the
     * structured user and project references with their explicit type, the
     * bare handles without one.
     *
     * @return list<array{type: MentionType|null, handle: string}>
     */
    public static function extractReferences(string $markdown): array
    {
        /** @var list<array{type: MentionType, handle: string}> $references */
        $references = [];

        $text = (string) preg_replace_callback(
            self::REFERENCE_LINK_PATTERN,
            function (array $match) use (&$references): string {
                $reference = TaskrReference::parseUri($match[1]);
                $type = $reference === null ? null : MentionType::tryFrom($reference['type']);

                if ($reference !== null && $type !== null) {
                    $references[] = ['type' => $type, 'handle' => strtolower($reference['id'])];
                }

                // The link leaves a blank: its label is a display name,
                // never a bare handle to read again.
                return ' ';
            },
            self::withoutCode($markdown),
        );

        if (preg_match_all(self::HANDLE_PATTERN, $text, $matches) > 0) {
            foreach (array_map('strtolower', $matches[1]) as $handle) {
                $references[] = ['type' => null, 'handle' => $handle];
            }
        }

        return $references;
    }

    /**
     * Resolve the mention references of a body into mention targets.
     *
     * @param  string|null  $projectId  Project of the source — the issue, or the page —, or null for a transverse knowledge page, whose audience is the full members of the workspace.
     * @return list<array{user: User, type: MentionType, projectId: string|null}>
     */
    public static function resolve(Workspace $workspace, ?User $author, string $body, ?string $projectId): array
    {
        $context = app(WorkspaceContext::class);

        $members = $workspace->members()
            ->get()
            ->mapWithKeys(fn (User $member) => [mb_strtolower((string) $member->handle) => $member]);

        // Without an author — a trusted internal write — no perimeter
        // restricts the project mentions.
        $authorScope = $author === null ? null : $context->accessibleProjectIds($author);

        $projects = $workspace->projects()
            ->when($authorScope !== null, fn ($query) => $query->whereIn('id', $authorScope))
            ->get()
            ->mapWithKeys(fn (Project $project) => [mb_strtolower((string) $project->handle) => $project]);

        /** @var array<int, array{user: User, type: MentionType, projectId: string|null}> $targets */
        $targets = [];

        foreach (self::extractReferences($body) as $reference) {
            $handle = $reference['handle'];

            if ($reference['type'] !== MentionType::Project && $members->has($handle)) {
                $member = $members[$handle];
                $targets[$member->getKey()] ??= ['user' => $member, 'type' => MentionType::User, 'projectId' => null];

                continue;
            }

            // An explicit user reference never falls back to a project of
            // the same handle.
            if ($reference['type'] === MentionType::User) {
                continue;
            }

            $project = $projects[$handle] ?? null;

            if ($project === null) {
                continue; // Unknown handle: ignored silently.
            }

            foreach ($project->members()->get() as $member) {
                $targets[$member->getKey()] ??= ['user' => $member, 'type' => MentionType::Project, 'projectId' => $project->getKey()];
            }
        }

        return array_values(array_filter(
            $targets,
            function (array $target) use ($author, $context, $projectId): bool {
                if ($author !== null && $target['user']->getKey() === $author->getKey()) {
                    return false;
                }

                return self::canReachSource($context, $target['user'], $projectId);
            },
        ));
    }

    /**
     * Whether a recipient can open the source the mention sits on: its
     * project, or — for a transverse knowledge page — the full-member
     * surfaces of the workspace, which a workspace guest never sees.
     */
    private static function canReachSource(WorkspaceContext $context, User $recipient, ?string $projectId): bool
    {
        if ($projectId === null) {
            return $context->seesTransverseKnowledgePages($recipient);
        }

        $scope = $context->accessibleProjectIds($recipient);

        return $scope === null || in_array($projectId, $scope, true);
    }

    /**
     * The body with its code blanked: a fence takes its whole block, an
     * inline span itself. The blanks keep the words apart, so no new
     * handle is glued together by the removal.
     */
    private static function withoutCode(string $markdown): string
    {
        $text = (string) preg_replace(self::CODE_BLOCK_PATTERN, ' ', $markdown);

        return (string) preg_replace(self::CODE_SPAN_PATTERN, ' ', $text);
    }
}
