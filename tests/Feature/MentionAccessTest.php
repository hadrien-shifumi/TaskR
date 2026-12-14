<?php

namespace Tests\Feature;

use App\Actions\Comments\AddComment;
use App\Actions\Issues\CreateIssue;
use App\Actions\Knowledge\CreateKnowledgePage;
use App\Actions\Knowledge\DeleteKnowledgePage;
use App\Actions\Knowledge\RestoreKnowledgePage;
use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Actions\Workspaces\UpdateMemberWorkspaceRole;
use App\Models\Comment;
use App\Models\Issue;
use App\Models\KnowledgePage;
use App\Models\Membership;
use App\Models\Mention;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Opening a mention lands on its source, and a mention the account may
 * not reach fails exactly like one that does not exist — whatever the
 * source and whatever the reason: another account's row, a roster that
 * shrank, a trashed page, a transverse page for a guest.
 */
class MentionAccessTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: Workspace}
     */
    private function setupWorkspace(): array
    {
        Queue::fake();

        $owner = User::factory()->create(['name' => 'Owner', 'handle' => 'owner']);
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($workspace);

        return [$owner, $workspace];
    }

    private function addUser(Workspace $workspace, string $handle, string $name, string $role = 'member'): User
    {
        $user = User::factory()->create(['name' => $name, 'handle' => $handle]);
        Membership::create([
            'user_id' => $user->id,
            'workspace_id' => $workspace->id,
            'role' => $role,
        ]);

        return $user;
    }

    /**
     * One mention of each source for the given handle, all written by the
     * author on the project: an issue description, a comment on that
     * issue, a page attached to the project and a transverse page.
     *
     * @return array{0: Issue, 1: Comment, 2: KnowledgePage, 3: KnowledgePage}
     */
    private function mentionOnEverySource(Workspace $workspace, User $author, Project $project, string $handle): array
    {
        $issue = CreateIssue::run($workspace, [
            'project_id' => $project->id,
            'title' => 'Bug du formulaire',
            'description' => "@{$handle} la description.",
        ], $author);
        $comment = AddComment::run($issue, $author, "@{$handle} le commentaire.");
        $page = CreateKnowledgePage::run($workspace, $author, [
            'title' => 'Guide',
            'body' => "@{$handle} la page.",
            'project_id' => $project->id,
        ]);
        $transverse = CreateKnowledgePage::run($workspace, $author, [
            'title' => 'Charte',
            'body' => "@{$handle} la page transverse.",
        ]);

        return [$issue, $comment, $page, $transverse];
    }

    private function mentionOf(string $sourceType, Issue|Comment|KnowledgePage $source): Mention
    {
        return Mention::query()
            ->where('mentionable_type', $sourceType)
            ->where('mentionable_id', $source->id)
            ->firstOrFail();
    }

    /**
     * @param  array<int, array{0: string, 1: Issue|Comment|KnowledgePage}>  $sources
     */
    private function assertEveryMentionIsNotFound(User $actor, Workspace $workspace, array $sources): void
    {
        foreach ($sources as [$sourceType, $source]) {
            $mention = $this->mentionOf($sourceType, $source);

            $this->actingAs($actor)->withSession(['workspace_id' => $workspace->id])
                ->post(route('mentions.read', $mention->id))
                ->assertNotFound();

            $this->assertNull($mention->fresh()->read_at);
        }
    }

    public function test_marking_mention_read_redirects_to_issue_comment_or_knowledge_page(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $project = CreateProject::run($workspace, $owner, ['name' => 'Site Vitrine']);
        $alice = $this->addUser($workspace, 'alice', 'Alice');
        $project->projectMembers()->create(['user_id' => $alice->id, 'role' => 'member']);
        [$issue, $comment, $page, $transverse] = $this->mentionOnEverySource($workspace, $owner, $project, 'alice');

        $this->actingAs($alice)->withSession(['workspace_id' => $workspace->id])
            ->post(route('mentions.read', $this->mentionOf('comment', $comment)->id))
            ->assertRedirect(route('issues.show', $issue->id).'#comment-'.$comment->id);

        $this->actingAs($alice)->withSession(['workspace_id' => $workspace->id])
            ->post(route('mentions.read', $this->mentionOf('issue', $issue)->id))
            ->assertRedirect(route('issues.show', $issue->id));

        $this->actingAs($alice)->withSession(['workspace_id' => $workspace->id])
            ->post(route('mentions.read', $this->mentionOf('knowledge_page', $page)->id))
            ->assertRedirect(route('knowledge.show', $page->id));

        $this->actingAs($alice)->withSession(['workspace_id' => $workspace->id])
            ->post(route('mentions.read', $this->mentionOf('knowledge_page', $transverse)->id))
            ->assertRedirect(route('knowledge.show', $transverse->id));

        $this->assertSame(4, Mention::query()->whereNotNull('read_at')->count());
    }

    public function test_marking_mention_read_returns_404_once_the_source_left_the_recipient_perimeter(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $project = CreateProject::run($workspace, $owner, ['name' => 'Site Vitrine']);
        $gina = $this->addUser($workspace, 'gina', 'Gina', 'guest');
        $rosterRow = $project->projectMembers()->create(['user_id' => $gina->id, 'role' => 'member']);
        [$issue, $comment, $page] = $this->mentionOnEverySource($workspace, $owner, $project, 'gina');

        // Gina is a guest: no transverse page mention was ever written.
        $this->assertDatabaseCount('mentions', 3);

        // The roster shrinks: every source of the project is now out of
        // Gina's reach, and its mentions fail like they never existed.
        $rosterRow->delete();

        $this->assertEveryMentionIsNotFound($gina, $workspace, [
            ['issue', $issue],
            ['comment', $comment],
            ['knowledge_page', $page],
        ]);
    }

    public function test_marking_mention_read_returns_404_for_a_transverse_page_mention_to_a_guest(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $alice = $this->addUser($workspace, 'alice', 'Alice');
        $transverse = CreateKnowledgePage::run($workspace, $owner, ['title' => 'Charte', 'body' => '@alice à lire.']);
        $mention = $this->mentionOf('knowledge_page', $transverse);

        // Alice wrote nothing: the owner downgrades her to guest.
        UpdateMemberWorkspaceRole::run($workspace, $alice, ['role' => 'guest'], $owner);

        $this->assertEveryMentionIsNotFound($alice, $workspace, [['knowledge_page', $transverse]]);

        $this->actingAs($alice)->withSession(['workspace_id' => $workspace->id])->get(route('mentions.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $props) => $props->has('mentions', 0)->where('unreadCount', 0));
        $this->actingAs($alice)->withSession(['workspace_id' => $workspace->id])->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $props) => $props->where('unreadMentions', 0));
    }

    public function test_marking_mention_read_returns_404_for_another_accounts_mention_whatever_the_source(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $project = CreateProject::run($workspace, $owner, ['name' => 'Site Vitrine']);
        $alice = $this->addUser($workspace, 'alice', 'Alice');
        $bob = $this->addUser($workspace, 'bob', 'Bob');
        $project->projectMembers()->create(['user_id' => $alice->id, 'role' => 'member']);
        $project->projectMembers()->create(['user_id' => $bob->id, 'role' => 'member']);
        [$issue, $comment, $page, $transverse] = $this->mentionOnEverySource($workspace, $owner, $project, 'alice');

        // Bob can open every source: another account's row still fails
        // like a non-existent mention.
        $this->assertEveryMentionIsNotFound($bob, $workspace, [
            ['issue', $issue],
            ['comment', $comment],
            ['knowledge_page', $page],
            ['knowledge_page', $transverse],
        ]);
    }

    public function test_marking_all_mentions_read_skips_the_unreachable_ones(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $project = CreateProject::run($workspace, $owner, ['name' => 'Site Vitrine']);
        $alice = $this->addUser($workspace, 'alice', 'Alice');
        $project->projectMembers()->create(['user_id' => $alice->id, 'role' => 'member']);
        [, $comment, , $transverse] = $this->mentionOnEverySource($workspace, $owner, $project, 'alice');
        $commentMention = $this->mentionOf('comment', $comment);
        $pageMention = $this->mentionOf('knowledge_page', $transverse);

        DeleteKnowledgePage::run($transverse, $owner);

        $this->actingAs($alice)->withSession(['workspace_id' => $workspace->id])
            ->post(route('mentions.read-all'))
            ->assertRedirect(route('mentions.index'));

        // The reachable ones are read; the trashed page's row stays
        // unread, and comes back that way once the page is restored.
        $this->assertNotNull($commentMention->fresh()->read_at);
        $this->assertNull($pageMention->fresh()->read_at);

        RestoreKnowledgePage::run($transverse, $owner);

        $this->actingAs($alice)->withSession(['workspace_id' => $workspace->id])->get(route('mentions.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $props) => $props->has('mentions', 4)->where('unreadCount', 1));
    }

    public function test_the_workspace_owner_sees_the_mentions_of_every_source(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $project = CreateProject::run($workspace, $owner, ['name' => 'Site Vitrine']);
        $alice = $this->addUser($workspace, 'alice', 'Alice');
        $project->projectMembers()->create(['user_id' => $alice->id, 'role' => 'member']);
        $this->mentionOnEverySource($workspace, $alice, $project, 'owner');

        // The owner carries no team line: unrestricted, on every source.
        $this->actingAs($owner)->withSession(['workspace_id' => $workspace->id])->get(route('mentions.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $props) => $props->has('mentions', 4)->where('unreadCount', 4));
        $this->actingAs($owner)->withSession(['workspace_id' => $workspace->id])->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $props) => $props->where('unreadMentions', 4));
    }
}
