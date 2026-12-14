<?php

namespace Tests\Unit;

use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Enums\MentionType;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Support\MentionParser;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MentionParserTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: Workspace}
     */
    private function setupWorkspace(): array
    {
        $owner = User::factory()->create(['name' => 'Owner', 'handle' => 'owner']);
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($workspace);

        return [$owner, $workspace];
    }

    private function addUser(Workspace $workspace, string $handle, string $role = 'member'): User
    {
        $user = User::factory()->create(['name' => ucfirst($handle), 'handle' => $handle]);
        Membership::create([
            'user_id' => $user->id,
            'workspace_id' => $workspace->id,
            'role' => $role,
        ]);

        return $user;
    }

    /**
     * @param  list<array{user: User, type: MentionType, projectId: string|null}>  $targets
     * @return list<int>
     */
    private function recipientIds(array $targets): array
    {
        return array_map(fn (array $target): int => $target['user']->id, $targets);
    }

    public function test_extracts_a_single_handle(): void
    {
        $this->assertSame(['alice'], MentionParser::extractHandles('Coucou @alice !'));
    }

    public function test_extracts_multiple_handles(): void
    {
        $this->assertSame(
            ['alice', 'bob'],
            MentionParser::extractHandles('Hey @alice and @bob, check this.'),
        );
    }

    public function test_extracts_handles_at_line_start_and_after_punctuation(): void
    {
        $this->assertSame(
            ['bob', 'alice'],
            MentionParser::extractHandles("@bob\n(@alice) yes,@alice!"),
        );
    }

    public function test_email_addresses_are_not_mentions(): void
    {
        $this->assertSame([], MentionParser::extractHandles('foo@bar.com'));
        $this->assertSame(
            ['alice'],
            MentionParser::extractHandles('Contact bob at bob@taskr.io, or @alice.'),
        );
    }

    public function test_duplicate_handles_are_deduplicated(): void
    {
        $this->assertSame(['bob'], MentionParser::extractHandles('@bob @BOB @Bob'));
    }

    public function test_structured_links_and_raw_handles_are_deduplicated(): void
    {
        $this->assertSame(
            ['hadrien', 'taskr'],
            MentionParser::extractHandles('[@Hadrien](taskr://user/hadrien), [@Taskr](taskr://project/taskr) et @hadrien brut.'),
        );
    }

    public function test_code_spans_and_fenced_code_blocks_are_not_mentions(): void
    {
        $body = implode("\n", [
            'Demandez à `@bob` ou à @alice.',
            '',
            '```php',
            '// ping @carol',
            "echo '@dave';",
            '```',
            '',
            '~~~',
            '@erin dans une clôture tilde',
            '~~~',
            '',
            '```md',
            '[@Frank](taskr://user/frank) dans une clôture',
            '```',
        ]);

        $this->assertSame(['alice'], MentionParser::extractHandles($body));
    }

    public function test_an_unclosed_fence_hides_the_rest_of_the_body(): void
    {
        $this->assertSame(['alice'], MentionParser::extractHandles("@alice\n```\n@bob jamais refermé"));
    }

    public function test_mention_parser_resolves_structured_taskr_user_and_project_links_and_raw_handles(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $project = CreateProject::run($workspace, $owner, ['name' => 'Taskr']);
        $hadrien = $this->addUser($workspace, 'hadrien');
        $alice = $this->addUser($workspace, 'alice');
        $project->projectMembers()->create(['user_id' => $hadrien->id, 'role' => 'member']);
        $project->projectMembers()->create(['user_id' => $alice->id, 'role' => 'member']);

        $targets = MentionParser::resolve(
            $workspace,
            $owner,
            '[@Hadrien](taskr://user/hadrien), [@Taskr](taskr://project/taskr) et @hadrien brut.',
            $project->id,
        );

        // Hadrien is named three ways and notified once, as a direct
        // mention; Alice comes from the project mention.
        $this->assertCount(2, $targets);
        $this->assertSame($hadrien->id, $targets[0]['user']->id);
        $this->assertSame(MentionType::User, $targets[0]['type']);
        $this->assertNull($targets[0]['projectId']);
        $this->assertSame($alice->id, $targets[1]['user']->id);
        $this->assertSame(MentionType::Project, $targets[1]['type']);
        $this->assertSame($project->id, $targets[1]['projectId']);
    }

    public function test_a_structured_link_is_read_by_its_destination_never_by_its_label(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $project = CreateProject::run($workspace, $owner, ['name' => 'Site Vitrine']);
        $bob = $this->addUser($workspace, 'bob');
        $project->projectMembers()->create(['user_id' => $bob->id, 'role' => 'member']);

        // "bob-martin" is nobody's handle: the label "@Bob" must not turn
        // the link into a mention of bob.
        $unknown = MentionParser::resolve($workspace, $owner, '[@Bob Martin](taskr://user/bob-martin) bonjour.', $project->id);
        $known = MentionParser::resolve($workspace, $owner, '[@Robert](taskr://user/bob) bonjour.', $project->id);

        $this->assertSame([], $unknown);
        $this->assertSame([$bob->id], $this->recipientIds($known));
    }

    public function test_issue_and_knowledge_references_are_not_mentions(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        $targets = MentionParser::resolve(
            $workspace,
            $owner,
            '[#Ticket](taskr://issue/01HZXZZZZZZZZZZZZZZZZZZZZZ) et [_Page](taskr://knowledge/01HZXZZZZZZZZZZZZZZZZZZZZZ)',
            'irrelevant-project-id',
        );

        $this->assertSame([], $targets);
        $this->assertSame([], MentionParser::extractHandles('[_Page](taskr://knowledge/01HZXZZZZZZZZZZZZZZZZZZZZZ)'));
    }

    public function test_a_structured_project_link_reaches_the_project_even_when_a_member_shares_its_handle(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $project = CreateProject::run($workspace, $owner, ['name' => 'Taskr']);
        $alice = $this->addUser($workspace, 'alice');
        $taskr = $this->addUser($workspace, 'taskr');
        $project->projectMembers()->create(['user_id' => $alice->id, 'role' => 'member']);
        $project->projectMembers()->create(['user_id' => $taskr->id, 'role' => 'member']);

        // A bare handle keeps naming the member...
        $bare = MentionParser::resolve($workspace, $owner, '@taskr', $project->id);
        $this->assertSame([$taskr->id], $this->recipientIds($bare));
        $this->assertSame(MentionType::User, $bare[0]['type']);

        // ...the structured link names the project, and its whole team.
        $structured = MentionParser::resolve($workspace, $owner, '[@Taskr](taskr://project/taskr)', $project->id);
        $this->assertSame([$alice->id, $taskr->id], $this->recipientIds($structured));
        $this->assertSame(MentionType::Project, $structured[0]['type']);
    }

    public function test_a_structured_user_link_reaches_the_member_even_when_a_project_shares_its_handle(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $project = CreateProject::run($workspace, $owner, ['name' => 'Taskr']);
        $alice = $this->addUser($workspace, 'alice');
        $taskr = $this->addUser($workspace, 'taskr');
        $project->projectMembers()->create(['user_id' => $alice->id, 'role' => 'member']);
        $project->projectMembers()->create(['user_id' => $taskr->id, 'role' => 'member']);

        // Alice sits on the project team: a fallback to the project would
        // notify her too.
        $targets = MentionParser::resolve($workspace, $owner, '[@Taskr](taskr://user/taskr)', $project->id);

        $this->assertSame([$taskr->id], $this->recipientIds($targets));
        $this->assertSame(MentionType::User, $targets[0]['type']);
    }

    public function test_a_transverse_source_targets_full_members_only(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $alice = $this->addUser($workspace, 'alice');
        $this->addUser($workspace, 'gina', 'guest');

        // No project: a transverse knowledge page, a full-member surface.
        $targets = MentionParser::resolve($workspace, $owner, '@alice @gina', null);

        $this->assertSame([$alice->id], $this->recipientIds($targets));
    }

    public function test_a_transverse_source_explodes_a_project_mention_to_its_full_members_only(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $project = CreateProject::run($workspace, $owner, ['name' => 'Taskr']);
        $alice = $this->addUser($workspace, 'alice');
        $gina = $this->addUser($workspace, 'gina', 'guest');
        $project->projectMembers()->create(['user_id' => $alice->id, 'role' => 'member']);
        $project->projectMembers()->create(['user_id' => $gina->id, 'role' => 'member']);

        $targets = MentionParser::resolve($workspace, $owner, '@taskr', null);

        $this->assertSame([$alice->id], $this->recipientIds($targets));
        $this->assertSame(MentionType::Project, $targets[0]['type']);
        $this->assertSame($project->id, $targets[0]['projectId']);
    }

    public function test_a_null_author_excludes_nobody(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $project = CreateProject::run($workspace, $owner, ['name' => 'Taskr']);

        // An internal write without an actor: no self to exclude, no
        // perimeter to apply to the project mentions.
        $targets = MentionParser::resolve($workspace, null, '@owner @taskr', $project->id);

        $this->assertSame([$owner->id], $this->recipientIds($targets));
        $this->assertSame(MentionType::User, $targets[0]['type']);
    }

    public function test_handles_are_matched_case_insensitively_during_resolution(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $bob = $this->addUser($workspace, 'bob');

        // The mention resolves within a project: bob must hold a team
        // line on it to be a valid target.
        $project = CreateProject::run($workspace, $owner, ['name' => 'Site Vitrine']);
        $project->projectMembers()->create(['user_id' => $bob->id, 'role' => 'member']);

        $targets = MentionParser::resolve($workspace, $owner, 'Salut @BOB !', $project->id);

        $this->assertCount(1, $targets);
        $this->assertSame($bob->id, $targets[0]['user']->id);
        $this->assertSame(MentionType::User, $targets[0]['type']);
        $this->assertNull($targets[0]['projectId']);
    }

    public function test_unknown_handles_are_ignored_silently(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $this->addUser($workspace, 'bob');

        $targets = MentionParser::resolve($workspace, $owner, 'Salut @ghost !', 'irrelevant-project-id');

        $this->assertSame([], $targets);
    }

    public function test_self_mention_is_excluded(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        $targets = MentionParser::resolve($workspace, $owner, 'Moi @owner je me mentionne.', 'irrelevant-project-id');

        $this->assertSame([], $targets);
    }

    public function test_a_direct_mention_wins_over_a_project_mention_of_the_same_user(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $project = CreateProject::run($workspace, $owner, ['name' => 'Site Vitrine']);
        $bob = $this->addUser($workspace, 'bob');
        $project->projectMembers()->create(['user_id' => $bob->id, 'role' => 'member']);

        // @bob is both a workspace member and... not a project handle, but the
        // user is a member of the mentioned project: deduplication keeps the
        // direct mention only.
        $targets = MentionParser::resolve($workspace, $owner, '@bob @site-vitrine on y va.', $project->id);

        $this->assertCount(1, $targets);
        $this->assertSame($bob->id, $targets[0]['user']->id);
        $this->assertSame(MentionType::User, $targets[0]['type']);
    }

    public function test_a_project_mention_is_exploded_per_project_member(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $project = CreateProject::run($workspace, $owner, ['name' => 'Site Vitrine']);
        $alice = $this->addUser($workspace, 'alice');
        $bob = $this->addUser($workspace, 'bob');
        $project->projectMembers()->create(['user_id' => $alice->id, 'role' => 'member']);
        $project->projectMembers()->create(['user_id' => $bob->id, 'role' => 'member']);

        // The author is a project member too (auto-onboarded) but is never
        // notified of their own mention.
        $targets = MentionParser::resolve($workspace, $owner, '@site-vitrine on y va.', $project->id);

        $this->assertCount(2, $targets);
        $this->assertSame($alice->id, $targets[0]['user']->id);
        $this->assertSame(MentionType::Project, $targets[0]['type']);
        $this->assertSame($project->id, $targets[0]['projectId']);
        $this->assertSame($bob->id, $targets[1]['user']->id);
        $this->assertSame(MentionType::Project, $targets[1]['type']);
        $this->assertSame($project->id, $targets[1]['projectId']);
    }
}
