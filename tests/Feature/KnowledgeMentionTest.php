<?php

namespace Tests\Feature;

use App\Actions\Knowledge\CreateKnowledgePage;
use App\Actions\Knowledge\DeleteKnowledgePage;
use App\Actions\Knowledge\ForceDeleteKnowledgePage;
use App\Actions\Knowledge\RestoreKnowledgePage;
use App\Actions\Knowledge\RestoreKnowledgePageVersion;
use App\Actions\Knowledge\UpdateKnowledgePage;
use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Models\Membership;
use App\Models\Mention;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class KnowledgeMentionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: Workspace}
     */
    private function setupWorkspace(): array
    {
        // The page writes dispatch a vectorization job; the sync queue
        // would run it against a provider the suite cannot reach.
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

    public function test_creating_and_updating_knowledge_page_syncs_mentions_and_respects_transverse_scope(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $project = CreateProject::run($workspace, $owner, ['name' => 'Site Vitrine']);
        $alice = $this->addUser($workspace, 'alice', 'Alice');
        $gina = $this->addUser($workspace, 'gina', 'Gina', 'guest');
        $bob = $this->addUser($workspace, 'bob', 'Bob');
        $project->projectMembers()->create(['user_id' => $alice->id, 'role' => 'member']);
        $project->projectMembers()->create(['user_id' => $gina->id, 'role' => 'member']);

        // A page attached to the project reaches whoever can open the
        // project, a workspace guest on its team included.
        $page = CreateKnowledgePage::run($workspace, $owner, [
            'title' => 'Guide',
            'body' => '@alice @gina @bob, votre avis ?',
            'project_id' => $project->id,
        ]);

        $this->assertDatabaseHas('mentions', [
            'workspace_id' => $workspace->id,
            'mentionable_type' => 'knowledge_page',
            'mentionable_id' => $page->id,
            'author_id' => $owner->id,
            'user_id' => $alice->id,
            'type' => 'user',
            'read_at' => null,
        ]);
        $this->assertDatabaseHas('mentions', ['mentionable_id' => $page->id, 'user_id' => $gina->id]);
        $this->assertDatabaseMissing('mentions', ['mentionable_id' => $page->id, 'user_id' => $bob->id]);
        $this->assertDatabaseCount('mentions', 2);

        // A transverse page reaches the full members only: never a
        // workspace guest, even one who would see the project page.
        $transverse = CreateKnowledgePage::run($workspace, $owner, [
            'title' => 'Charte',
            'body' => '@alice @gina @bob, votre avis ?',
        ]);

        $this->assertDatabaseHas('mentions', ['workspace_id' => $workspace->id, 'mentionable_id' => $transverse->id, 'user_id' => $alice->id]);
        $this->assertDatabaseHas('mentions', ['mentionable_id' => $transverse->id, 'user_id' => $bob->id]);
        $this->assertDatabaseMissing('mentions', ['mentionable_id' => $transverse->id, 'user_id' => $gina->id]);
        $this->assertDatabaseCount('mentions', 4);

        // Alice rewrites the project page: the mentions follow the text,
        // under her name. Bob has no access to this project: left out.
        UpdateKnowledgePage::run($page, $alice, [
            'title' => 'Guide',
            'body' => 'Merci @gina. @bob, ton avis ?',
            'project_id' => $project->id,
        ]);

        $this->assertDatabaseHas('mentions', [
            'mentionable_id' => $page->id,
            'author_id' => $alice->id,
            'user_id' => $gina->id,
            'read_at' => null,
        ]);
        $this->assertDatabaseMissing('mentions', ['mentionable_id' => $page->id, 'user_id' => $alice->id]);
        $this->assertDatabaseMissing('mentions', ['mentionable_id' => $page->id, 'user_id' => $bob->id]);
        $this->assertDatabaseCount('mentions', 3);
    }

    public function test_mentions_stay_bound_to_the_workspace_of_their_page(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $alice = $this->addUser($workspace, 'alice', 'Alice');
        $other = CreateWorkspace::run($alice, ['name' => 'ZZZ Personal']);
        app(WorkspaceContext::class)->set($workspace);

        // Alice's current workspace is another one; the page lives here.
        $alice->forceFill(['current_workspace_id' => $other->id])->save();

        $page = CreateKnowledgePage::run($workspace, $owner, ['title' => 'Charte', 'body' => '@alice bonjour.']);

        $mention = Mention::query()->where('mentionable_id', $page->id)->firstOrFail();
        $this->assertSame($workspace->id, $mention->workspace_id);
        $this->assertSame('knowledge_page', $mention->mentionable_type);

        // Under the other workspace's scope, the mention is unreachable.
        app(WorkspaceContext::class)->set($other);
        $this->assertSame(0, Mention::query()->where('mentionable_id', $page->id)->count());
    }

    public function test_trashing_and_restoring_knowledge_page_hides_and_restores_mentions(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $alice = $this->addUser($workspace, 'alice', 'Alice');
        $page = CreateKnowledgePage::run($workspace, $owner, ['title' => 'Charte', 'body' => '@alice à lire absolument.']);
        $mention = Mention::query()->where('mentionable_id', $page->id)->firstOrFail();

        $this->actingAs($alice)->withSession(['workspace_id' => $workspace->id])->get(route('mentions.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $props) => $props->has('mentions', 1)->where('unreadCount', 1));

        DeleteKnowledgePage::run($page, $owner);

        $this->actingAs($alice)->withSession(['workspace_id' => $workspace->id])->get(route('mentions.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $props) => $props->has('mentions', 0)->where('unreadCount', 0));
        $this->actingAs($alice)->withSession(['workspace_id' => $workspace->id])->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $props) => $props->where('unreadMentions', 0));

        // A trashed page answers like a mention that never existed, and
        // is not marked read by the attempt.
        $this->actingAs($alice)->withSession(['workspace_id' => $workspace->id])
            ->post(route('mentions.read', $mention->id))
            ->assertNotFound();
        $this->assertNull($mention->fresh()->read_at);

        RestoreKnowledgePage::run($page, $owner);

        // The rows were masked, not destroyed: the mention is back, still
        // unread, as it was before the trash.
        $this->actingAs($alice)->withSession(['workspace_id' => $workspace->id])->get(route('mentions.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $props) => $props
                ->has('mentions', 1)
                ->where('mentions.0.id', $mention->id)
                ->where('unreadCount', 1));
    }

    public function test_force_deleting_a_knowledge_page_removes_its_mentions(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $alice = $this->addUser($workspace, 'alice', 'Alice');
        $page = CreateKnowledgePage::run($workspace, $owner, ['title' => 'Charte', 'body' => '@alice à lire.']);

        // The trash keeps the rows, masked.
        DeleteKnowledgePage::run($page, $owner);
        $this->assertDatabaseCount('mentions', 1);

        ForceDeleteKnowledgePage::run($page, $owner);

        $this->assertDatabaseCount('mentions', 0);
    }

    public function test_purging_the_knowledge_trash_removes_mentions_without_a_workspace_context(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $alice = $this->addUser($workspace, 'alice', 'Alice');
        $page = CreateKnowledgePage::run($workspace, $owner, ['title' => 'Charte', 'body' => '@alice à lire.']);
        DeleteKnowledgePage::run($page, $owner);
        $page->forceFill(['deleted_at' => now()->subDays(31)])->save();

        // The scheduled command runs for every workspace at once, with
        // no workspace bound to the context.
        app(WorkspaceContext::class)->set(null);

        $this->artisan('knowledge:purge-trash')->assertSuccessful();

        $this->assertDatabaseCount('mentions', 0);
    }

    public function test_restoring_an_older_version_resyncs_the_page_mentions(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $alice = $this->addUser($workspace, 'alice', 'Alice');
        $bob = $this->addUser($workspace, 'bob', 'Bob');
        $page = CreateKnowledgePage::run($workspace, $owner, ['title' => 'Charte', 'body' => 'Version 1 : @alice.']);
        $firstVersion = $page->versions()->orderBy('created_at')->firstOrFail();

        UpdateKnowledgePage::run($page, $owner, ['title' => 'Charte', 'body' => 'Version 2 : @bob.']);
        $this->assertDatabaseHas('mentions', ['mentionable_id' => $page->id, 'user_id' => $bob->id]);
        $this->assertDatabaseMissing('mentions', ['mentionable_id' => $page->id, 'user_id' => $alice->id]);

        RestoreKnowledgePageVersion::run($page, $firstVersion, $owner);

        $this->assertDatabaseHas('mentions', ['mentionable_id' => $page->id, 'user_id' => $alice->id, 'author_id' => $owner->id]);
        $this->assertDatabaseMissing('mentions', ['mentionable_id' => $page->id, 'user_id' => $bob->id]);
    }

    public function test_moving_a_page_to_another_project_resyncs_its_mentions_to_the_new_audience(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $alpha = CreateProject::run($workspace, $owner, ['name' => 'Alpha']);
        $beta = CreateProject::run($workspace, $owner, ['name' => 'Beta']);
        $alice = $this->addUser($workspace, 'alice', 'Alice');
        $bob = $this->addUser($workspace, 'bob', 'Bob');
        $alpha->projectMembers()->create(['user_id' => $alice->id, 'role' => 'member']);
        $beta->projectMembers()->create(['user_id' => $bob->id, 'role' => 'member']);

        $page = CreateKnowledgePage::run($workspace, $owner, [
            'title' => 'Guide', 'body' => '@alice @bob', 'project_id' => $alpha->id,
        ]);
        $this->assertDatabaseHas('mentions', ['mentionable_id' => $page->id, 'user_id' => $alice->id]);
        $this->assertDatabaseMissing('mentions', ['mentionable_id' => $page->id, 'user_id' => $bob->id]);

        // Same text, new audience: the body did not change, the page moved.
        UpdateKnowledgePage::run($page, $owner, [
            'title' => 'Guide', 'body' => '@alice @bob', 'project_id' => $beta->id,
        ]);

        $this->assertDatabaseMissing('mentions', ['mentionable_id' => $page->id, 'user_id' => $alice->id]);
        $this->assertDatabaseHas('mentions', ['mentionable_id' => $page->id, 'user_id' => $bob->id]);
    }

    public function test_saving_a_page_without_content_change_keeps_its_mentions_and_their_read_state(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $alice = $this->addUser($workspace, 'alice', 'Alice');
        $page = CreateKnowledgePage::run($workspace, $owner, ['title' => 'Charte', 'body' => '@alice à lire.']);
        $mention = Mention::query()->where('mentionable_id', $page->id)->firstOrFail();
        $mention->update(['read_at' => now()->subHour()]);
        // Read back from the database: the stored precision is the one to compare.
        $readAt = $mention->fresh()->read_at;

        // A title change rewrites neither the body nor the audience.
        UpdateKnowledgePage::run($page, $owner, ['title' => 'Charte renommée', 'body' => '@alice à lire.']);

        $this->assertDatabaseCount('mentions', 1);
        $this->assertTrue($readAt->equalTo($mention->fresh()->read_at));
    }
}
