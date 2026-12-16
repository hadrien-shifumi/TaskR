<?php

namespace Tests\Feature;

use App\Actions\Comments\AddComment;
use App\Actions\Issues\CreateIssue;
use App\Actions\Knowledge\CreateKnowledgePage;
use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The mentions page: one list for the three sources, each row saying
 * where the mention was written, with an excerpt free of any technical
 * reference URI.
 */
class MentionPageTest extends TestCase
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

    /**
     * @return array{0: Project, 1: User}
     */
    private function setupTeam(Workspace $workspace, User $owner): array
    {
        $project = CreateProject::run($workspace, $owner, ['name' => 'Site Vitrine']);
        $alice = $this->addUser($workspace, 'alice', 'Alice');
        $project->projectMembers()->create(['user_id' => $alice->id, 'role' => 'member']);

        return [$project, $alice];
    }

    /**
     * One mention of Alice per source, each written with both syntaxes
     * and a minute apart, so the page order is deterministic: page,
     * issue, comment.
     *
     * @return array{0: Comment, 1: Issue, 2: KnowledgePage}
     */
    private function mentionOnEverySource(Workspace $workspace, User $owner, Project $project): array
    {
        $this->travelTo(now()->startOfMinute());
        $hostIssue = $this->createIssue($workspace, $project, $owner, 'Rien à signaler.');
        $comment = AddComment::run($hostIssue, $owner, '@alice et [@Site Vitrine](taskr://project/site-vitrine), votre avis ?');

        $this->travelTo(now()->addMinute());
        $issue = CreateIssue::run($workspace, [
            'project_id' => $project->id,
            'title' => 'Bug du formulaire',
            'description' => '[@Alice](taskr://user/alice) la description.',
        ], $owner);

        $this->travelTo(now()->addMinute());
        $page = CreateKnowledgePage::run($workspace, $owner, [
            'title' => 'Guide',
            'body' => '@alice la page.',
            'project_id' => $project->id,
        ]);

        return [$comment, $issue, $page];
    }

    private function createIssue(Workspace $workspace, Project $project, User $owner, string $description): Issue
    {
        return CreateIssue::run($workspace, [
            'project_id' => $project->id,
            'title' => 'Bug du formulaire',
            'description' => $description,
        ], $owner);
    }

    private function countQueriesOfTheMentionsPage(User $viewer, Workspace $workspace): int
    {
        // A first request absorbs whatever the test warms up once.
        $this->actingAs($viewer)->withSession(['workspace_id' => $workspace->id])->get(route('mentions.index'))->assertOk();

        DB::enableQueryLog();
        DB::flushQueryLog();

        try {
            $this->actingAs($viewer)->withSession(['workspace_id' => $workspace->id])->get(route('mentions.index'))->assertOk();
        } finally {
            $queries = DB::getQueryLog();
            DB::disableQueryLog();
        }

        return count($queries);
    }

    public function test_mention_excerpt_strips_taskr_urls_and_keeps_readable_labels(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        [$project, $alice] = $this->setupTeam($workspace, $owner);

        // A minute apart, so the newest first order is deterministic.
        $this->travelTo(now()->startOfMinute());
        $comment = AddComment::run(
            $this->createIssue($workspace, $project, $owner, 'Rien à signaler.'),
            $owner,
            'Salut [@Alice](taskr://user/alice) et [@Site Vitrine](taskr://project/site-vitrine), voyez [#12](taskr://issue/01HZXZZZZZZZZZZZZZZZZZZZZZ) : cc **@alice**.',
        );
        $this->travelTo(now()->addMinute());
        $issue = $this->createIssue($workspace, $project, $owner, '@alice : voir taskr://user/alice dans le texte, et [_Charte](taskr://knowledge/01HZXZZZZZZZZZZZZZZZZZZZZZ).');
        $this->travelTo(now()->addMinute());
        $page = CreateKnowledgePage::run($workspace, $owner, [
            'title' => 'Charte',
            'body' => "# Charte\n\n[@Alice](taskr://user/alice), **merci** de relire [le guide](https://example.com/guide).",
            'project_id' => $project->id,
        ]);

        $this->actingAs($alice)->withSession(['workspace_id' => $workspace->id])->get(route('mentions.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $props) => $props
                ->has('mentions', 3)
                // A reference reads as its label, a web link as its text.
                ->where('mentions.0.excerpt', 'Charte @Alice, merci de relire le guide.')
                // A bare URI vanishes; the knowledge reference keeps its title.
                ->where('mentions.1.excerpt', '@alice : voir dans le texte, et Charte.')
                ->where('mentions.2.excerpt', 'Salut @Alice et @Site Vitrine, voyez 12 : cc @alice.')
                ->where('mentions.0.sourceId', $page->id)
                ->where('mentions.1.sourceId', $issue->id)
                ->where('mentions.2.sourceId', $comment->id));
    }

    public function test_the_excerpt_never_shows_a_reference_uri_whatever_the_body(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        [$project, $alice] = $this->setupTeam($workspace, $owner);

        AddComment::run(
            $this->createIssue($workspace, $project, $owner, 'Rien à signaler.'),
            $owner,
            "@alice colle [@taskr://user/alice](taskr://user/alice) et TASKR://user/alice, puis une longue fin de phrase pour dépasser la limite d'extrait et vérifier qu'une coupure ne laisse rien paraître.",
        );

        $this->actingAs($alice)->withSession(['workspace_id' => $workspace->id])->get(route('mentions.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $props) => $props
                ->has('mentions', 1)
                ->where('mentions.0.excerpt', fn (string $excerpt): bool => ! str_contains(strtolower($excerpt), 'taskr://')));
    }

    public function test_the_mentions_page_labels_each_source(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        [$project, $alice] = $this->setupTeam($workspace, $owner);
        [$comment, $issue, $page] = $this->mentionOnEverySource($workspace, $owner, $project);

        $this->actingAs($alice)->withSession(['workspace_id' => $workspace->id])->get(route('mentions.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $props) => $props
                ->component('Mentions/Index/index-page')
                ->has('mentions', 3)
                ->where('unreadCount', 3)
                ->where('mentions.0.type', 'user')
                ->where('mentions.0.sourceType', 'knowledge_page')
                ->where('mentions.0.sourceId', $page->id)
                ->where('mentions.0.sourceTitle', 'Guide')
                ->where('mentions.0.authorName', 'Owner')
                ->where('mentions.0.excerpt', '@alice la page.')
                ->where('mentions.0.readAt', null)
                ->where('mentions.0.createdAt', fn (?string $createdAt): bool => $createdAt !== null)
                ->where('mentions.1.sourceType', 'issue')
                ->where('mentions.1.sourceId', $issue->id)
                ->where('mentions.1.sourceTitle', 'Bug du formulaire')
                ->where('mentions.1.authorName', 'Owner')
                ->where('mentions.2.sourceType', 'comment')
                ->where('mentions.2.sourceId', $comment->id)
                ->where('mentions.2.sourceTitle', 'Bug du formulaire')
                ->where('mentions.2.authorName', 'Owner')
                ->where('mentions.2.excerpt', '@alice et @Site Vitrine, votre avis ?'));
    }

    public function test_a_mention_written_by_nobody_shows_an_unknown_author(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        [$project, $alice] = $this->setupTeam($workspace, $owner);

        // A trusted internal write: no actor on the row, no creator on
        // the issue.
        $issue = $this->createIssue($workspace, $project, $owner, '@alice sans auteur.');
        Mention::query()->where('mentionable_id', $issue->id)->update(['author_id' => null]);
        $this->assertNull($issue->created_by);

        $this->actingAs($alice)->withSession(['workspace_id' => $workspace->id])->get(route('mentions.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $props) => $props
                ->has('mentions', 1)
                ->where('mentions.0.authorName', 'Unknown')
                ->where('mentions.0.excerpt', '@alice sans auteur.'));
    }

    public function test_the_mentions_page_query_count_does_not_grow_with_the_number_of_rows(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        [$project, $alice] = $this->setupTeam($workspace, $owner);
        [, $issue] = $this->mentionOnEverySource($workspace, $owner, $project);

        $withThreeRows = $this->countQueriesOfTheMentionsPage($alice, $workspace);

        // Five more sources: the page must answer with the same queries.
        AddComment::run($issue, $owner, '@alice un');
        AddComment::run($issue, $owner, '@alice deux');
        $this->createIssue($workspace, $project, $owner, '@alice trois');
        $this->createIssue($workspace, $project, $owner, '@alice quatre');
        CreateKnowledgePage::run($workspace, $owner, ['title' => 'Annexe', 'body' => '@alice cinq', 'project_id' => $project->id]);

        $this->actingAs($alice)->withSession(['workspace_id' => $workspace->id])->get(route('mentions.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $props) => $props->has('mentions', 8));

        $this->assertSame($withThreeRows, $this->countQueriesOfTheMentionsPage($alice, $workspace));
    }
}
