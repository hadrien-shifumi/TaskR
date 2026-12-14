<?php

namespace Tests\Feature;

use App\Actions\Comments\AddComment;
use App\Actions\Comments\DeleteComment;
use App\Actions\Issues\CreateIssue;
use App\Actions\Issues\DeleteIssue;
use App\Actions\Issues\UpdateIssue;
use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Models\Issue;
use App\Models\Membership;
use App\Models\Mention;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IssueMentionTest extends TestCase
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

    private function addUser(Workspace $workspace, string $handle, string $name): User
    {
        $user = User::factory()->create(['name' => $name, 'handle' => $handle]);
        Membership::create([
            'user_id' => $user->id,
            'workspace_id' => $workspace->id,
            'role' => 'member',
        ]);

        return $user;
    }

    private function addProject(Workspace $workspace, User $owner, string $name): Project
    {
        return CreateProject::run($workspace, $owner, ['name' => $name]);
    }

    /**
     * A project with Alice and Bob on its team: whoever is mentioned can
     * open the issue.
     *
     * @return array{0: Project, 1: User, 2: User}
     */
    private function setupTeam(Workspace $workspace, User $owner): array
    {
        $project = $this->addProject($workspace, $owner, 'Site Vitrine');
        $alice = $this->addUser($workspace, 'alice', 'Alice');
        $bob = $this->addUser($workspace, 'bob', 'Bob');
        $project->projectMembers()->create(['user_id' => $alice->id, 'role' => 'member']);
        $project->projectMembers()->create(['user_id' => $bob->id, 'role' => 'member']);

        return [$project, $alice, $bob];
    }

    private function createIssue(Workspace $workspace, Project $project, ?string $description, ?User $author = null): Issue
    {
        return CreateIssue::run($workspace, [
            'project_id' => $project->id,
            'title' => 'Bug du formulaire',
            'description' => $description,
        ], $author);
    }

    public function test_creating_and_updating_issue_description_syncs_mentions(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        [$project, $alice, $bob] = $this->setupTeam($workspace, $owner);

        // Both syntaxes, the editor's link and the bare handle.
        $issue = $this->createIssue($workspace, $project, '[@Alice](taskr://user/alice) peux-tu vérifier @site-vitrine ?', $owner);

        $this->assertDatabaseHas('mentions', [
            'workspace_id' => $workspace->id,
            'mentionable_type' => 'issue',
            'mentionable_id' => $issue->id,
            'author_id' => $owner->id,
            'user_id' => $alice->id,
            'type' => 'user',
            'project_id' => null,
            'read_at' => null,
        ]);
        $this->assertDatabaseHas('mentions', [
            'mentionable_id' => $issue->id,
            'user_id' => $bob->id,
            'type' => 'project',
            'project_id' => $project->id,
        ]);
        $this->assertDatabaseCount('mentions', 2);

        // Alice takes over and rewrites the description: the mentions
        // follow the text, under the name of whoever wrote it.
        $issue = UpdateIssue::run($issue, [
            'title' => 'Bug du formulaire',
            'description' => 'Relance : @bob prends la main (cc @alice).',
        ], $alice);

        $this->assertDatabaseMissing('mentions', ['mentionable_id' => $issue->id, 'user_id' => $alice->id]);
        $this->assertDatabaseHas('mentions', [
            'mentionable_type' => 'issue',
            'mentionable_id' => $issue->id,
            'author_id' => $alice->id,
            'user_id' => $bob->id,
            'type' => 'user',
            'read_at' => null,
        ]);
        $this->assertDatabaseCount('mentions', 1);
    }

    public function test_updating_an_issue_description_over_http_syncs_mentions(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        [$project, $alice] = $this->setupTeam($workspace, $owner);
        $issue = $this->createIssue($workspace, $project, 'Rien à signaler.', $owner);

        $this->actingAs($owner)
            ->withSession(['workspace_id' => $workspace->id])
            ->patch(route('issues.update', $issue->id), [
                'title' => 'Bug du formulaire',
                'description' => '@alice ton avis ?',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('mentions', [
            'mentionable_type' => 'issue',
            'mentionable_id' => $issue->id,
            'user_id' => $alice->id,
            'author_id' => $owner->id,
        ]);
        $this->assertDatabaseCount('mentions', 1);
    }

    public function test_an_issue_description_without_mention_creates_no_row(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        [$project] = $this->setupTeam($workspace, $owner);

        $this->createIssue($workspace, $project, 'Un mail à alice@example.com, et `@alice` dans du code.', $owner);
        $this->createIssue($workspace, $project, null, $owner);

        $this->assertDatabaseCount('mentions', 0);
    }

    public function test_an_issue_mention_never_reaches_a_recipient_outside_the_project(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $project = $this->addProject($workspace, $owner, 'Site Vitrine');
        // A full member with no team line on the project.
        $alice = $this->addUser($workspace, 'alice', 'Alice');

        $this->createIssue($workspace, $project, '@alice hors de ton périmètre.', $owner);

        $this->assertDatabaseCount('mentions', 0);
    }

    public function test_editing_only_the_title_keeps_the_issue_mentions_and_their_read_state(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        [$project, $alice] = $this->setupTeam($workspace, $owner);
        $issue = $this->createIssue($workspace, $project, '@alice à vérifier.', $owner);
        $mention = Mention::query()->where('mentionable_id', $issue->id)->firstOrFail();
        $mention->update(['read_at' => now()->subHour()]);
        // Read back from the database: the stored precision is the one to compare.
        $readAt = $mention->fresh()->read_at;

        // The description did not change: nothing is rewritten.
        UpdateIssue::run($issue, ['title' => 'Bug du formulaire (urgent)', 'description' => '@alice à vérifier.'], $owner);

        $this->assertDatabaseCount('mentions', 1);
        $this->assertTrue($readAt->equalTo($mention->fresh()->read_at));

        // The description changes: the mentions are replaced, read state
        // included — the rule the comments already follow.
        UpdateIssue::run($issue, ['title' => 'Bug du formulaire (urgent)', 'description' => '@alice à vérifier de nouveau.'], $owner);

        $this->assertDatabaseCount('mentions', 1);
        $this->assertDatabaseHas('mentions', ['mentionable_id' => $issue->id, 'user_id' => $alice->id, 'read_at' => null]);
        $this->assertNull($mention->fresh());
    }

    public function test_an_issue_synced_without_an_actor_excludes_nobody(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $project = $this->addProject($workspace, $owner, 'Site Vitrine');

        // A trusted internal write: no actor, no author recorded.
        $issue = $this->createIssue($workspace, $project, '@owner note pour plus tard.');

        $this->assertDatabaseHas('mentions', [
            'mentionable_id' => $issue->id,
            'user_id' => $owner->id,
            'author_id' => null,
        ]);
        $this->assertDatabaseCount('mentions', 1);
    }

    public function test_deleting_an_issue_removes_its_mentions_and_its_comments_mentions(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        [$project, $alice] = $this->setupTeam($workspace, $owner);
        $issue = $this->createIssue($workspace, $project, '@alice la description.', $owner);
        AddComment::run($issue, $owner, '@alice le commentaire.');
        $this->assertDatabaseCount('mentions', 2);

        DeleteIssue::run($issue, $owner);

        // No FK follows an issue anymore: nothing orphaned may remain.
        $this->assertDatabaseCount('mentions', 0);
    }

    public function test_deleting_a_comment_removes_its_mentions_only(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        [$project, $alice] = $this->setupTeam($workspace, $owner);
        $issue = $this->createIssue($workspace, $project, '@alice la description.', $owner);
        $comment = AddComment::run($issue, $owner, '@alice le commentaire.');
        AddComment::run($issue, $owner, 'Un commentaire sans mention.');

        DeleteComment::run($comment, $owner);

        $this->assertDatabaseHas('mentions', ['mentionable_type' => 'issue', 'mentionable_id' => $issue->id]);
        $this->assertDatabaseMissing('mentions', ['mentionable_type' => 'comment']);
        $this->assertDatabaseCount('mentions', 1);
    }

    public function test_updating_an_issue_description_keeps_its_comments_mentions(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        [$project, $alice, $bob] = $this->setupTeam($workspace, $owner);
        $issue = $this->createIssue($workspace, $project, '@alice la description.', $owner);
        $comment = AddComment::run($issue, $owner, '@bob le commentaire.');
        $commentMention = Mention::query()->where('mentionable_id', $comment->id)->firstOrFail();

        // The issue's own rows are the only ones an edit rewrites.
        UpdateIssue::run($issue, ['title' => 'Bug du formulaire', 'description' => 'Plus de mention ici.'], $owner);

        $this->assertDatabaseMissing('mentions', ['mentionable_type' => 'issue', 'mentionable_id' => $issue->id]);
        $this->assertDatabaseHas('mentions', ['id' => $commentMention->id, 'mentionable_type' => 'comment', 'user_id' => $bob->id]);
    }
}
