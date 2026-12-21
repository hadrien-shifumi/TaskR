<?php

namespace Tests\Feature;

use App\Actions\Knowledge\CreateKnowledgePage;
use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Enums\KnowledgeExportStatus;
use App\Jobs\RenderKnowledgeExportSection;
use App\Models\KnowledgeExport;
use App\Models\KnowledgePage;
use App\Models\Membership;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;
use App\Models\Workspace;
use App\Support\KnowledgeExportPages;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The request of a project's knowledge base PDF export. The route no
 * longer builds a file: it records the request (a frozen snapshot of the
 * pages), dispatches one render job per page and answers a redirect with
 * a flash. A second request while an export is still active answers
 * "already running" and creates nothing.
 */
class KnowledgeExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Knowledge pages vectorize asynchronously: the job never runs here.
        // The render jobs are asserted through the fake too.
        Queue::fake();

        $this->app->setLocale('fr');
    }

    /**
     * A workspace whose first project owns a nested tree, a glossary page,
     * a trashed page; plus a second project and a transverse page.
     *
     * @return array{0: User, 1: Workspace, 2: Project, 3: Project, 4: KnowledgePage, 5: KnowledgePage, 6: KnowledgePage}
     */
    private function setupWorkspaceWithPages(): array
    {
        $owner = User::factory()->create(['locale' => 'fr']);
        $workspace = CreateWorkspace::run($owner, ['name' => 'Studio Nova']);
        app(WorkspaceContext::class)->set($workspace);

        $alpha = CreateProject::run($workspace, $owner, ['name' => 'Site vitrine']);
        $beta = CreateProject::run($workspace, $owner, ['name' => 'Autre projet']);

        $page = fn (string $title, string $body, array $attributes = []) => CreateKnowledgePage::run($workspace, $owner, [
            'title' => $title,
            'body' => $body,
            'project_id' => $alpha->id,
            ...$attributes,
        ]);

        $zebra = $page('Zèbre', 'Le corps du zèbre.');
        $alphaRoot = $page('Alpha', 'Le corps alpha.');
        $page('Bêta', 'Le corps bêta.', ['parent_id' => $alphaRoot->id]);
        $middle = $page('Milieu', 'Le corps du milieu.', ['parent_id' => $alphaRoot->id]);
        $page('Feuille', 'Le corps de la feuille, profondément imbriqué.', ['parent_id' => $middle->id]);
        $glossary = $page('Lexique métier', 'MARKER-LEXIQUE : le vocabulaire du métier.', ['parent_id' => $alphaRoot->id]);

        $trashed = $page('Corbeille', 'MARKER-CORBEILLE : le corps oublié.');
        $trashed->delete();

        $pageBeta = CreateKnowledgePage::run($workspace, $owner, [
            'title' => 'Page Bêta', 'body' => 'MARKER-AUTRE-PROJET : le corps de l\'autre projet.', 'project_id' => $beta->id,
        ]);
        CreateKnowledgePage::run($workspace, $owner, [
            'title' => 'Page transverse', 'body' => 'MARKER-TRANSVERSE : le corps transverse.',
        ]);

        return [$owner, $workspace, $alpha, $beta, $glossary, $pageBeta, $zebra];
    }

    /**
     * A member (or guest) of the workspace, on the given project teams.
     *
     * @param  list<string>  $teamProjectIds
     */
    private function memberOf(Workspace $workspace, string $role, array $teamProjectIds = []): User
    {
        $user = User::factory()->create(['locale' => 'fr']);
        Membership::create(['user_id' => $user->id, 'workspace_id' => $workspace->id, 'role' => $role]);

        foreach ($teamProjectIds as $projectId) {
            ProjectMember::create(['project_id' => $projectId, 'user_id' => $user->id, 'role' => 'member']);
        }

        return $user;
    }

    // ── The route ────────────────────────────────────────────────────────

    public function test_export_requires_authentication(): void
    {
        $this->post(route('knowledge.export', ['project' => '01HXYPAGE0000000000000000A']))
            ->assertRedirect(route('login'));
    }

    public function test_export_route_answers_post_only_and_is_not_captured_by_the_page_route(): void
    {
        // A static segment ahead of /knowledge/{page}: "export" is never
        // taken for a page id. The old synchronous GET download is gone.
        $route = Route::getRoutes()->getByName('knowledge.export');

        $this->assertNotNull($route);
        $this->assertSame(['POST'], $route->methods());
        $this->assertSame('/knowledge/export', parse_url(route('knowledge.export'), PHP_URL_PATH));
    }

    public function test_export_refuses_a_missing_or_transverse_project(): void
    {
        [$owner] = $this->setupWorkspaceWithPages();

        // The scope is mandatory, and cannot be the transverse sentinel.
        $this->actingAs($owner)->postJson(route('knowledge.export'))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['project']);

        $this->actingAs($owner)->postJson(route('knowledge.export', ['project' => 'transverse']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['project']);
    }

    public function test_export_answers_not_found_for_an_unknown_project(): void
    {
        [$owner] = $this->setupWorkspaceWithPages();

        $this->actingAs($owner)
            ->postJson(route('knowledge.export', ['project' => '01HXYPAGE0000000000000000Z']))
            ->assertNotFound();
    }

    // ── Access ───────────────────────────────────────────────────────────

    public function test_export_is_invisible_for_a_member_without_access_to_the_project(): void
    {
        [$owner, $workspace, $alpha, $beta] = $this->setupWorkspaceWithPages();

        // A member who sits on no team of the project gets the answer of a
        // project that does not exist — never a confirmation it exists.
        $member = $this->memberOf($workspace, 'member', [$beta->id]);

        $this->actingAs($member)
            ->post(route('knowledge.export', ['project' => $alpha->id]))
            ->assertNotFound();

        $this->assertSame(0, KnowledgeExport::count(), 'No export request is recorded.');
    }

    public function test_export_accepts_a_guest_on_the_project_team(): void
    {
        [$owner, $workspace, $alpha, $beta, , $pageBeta] = $this->setupWorkspaceWithPages();

        // The guest reads the same pages as the project's scope filter: the
        // ones of its team, nothing else — the request follows the same rule.
        $guest = $this->memberOf($workspace, 'guest', [$beta->id]);

        $this->actingAs($guest)
            ->post(route('knowledge.export', ['project' => $beta->id]))
            ->assertRedirect(route('knowledge.index', ['project' => $beta->id]));

        $export = KnowledgeExport::withoutWorkspaceScope()->sole();

        $this->assertSame([$pageBeta->id], $export->page_ids, 'The snapshot holds the pages of the guest\'s project only.');
        $this->assertSame($beta->id, $export->project_id);
        $this->assertSame($guest->id, $export->requested_by);
    }

    public function test_export_stays_inside_the_current_workspace(): void
    {
        [$owner, $workspace] = $this->setupWorkspaceWithPages();

        // A project of another workspace is out of reach, by its id alone.
        $stranger = User::factory()->create();
        $otherWorkspace = CreateWorkspace::run($stranger, ['name' => 'Autre espace']);
        app(WorkspaceContext::class)->set($otherWorkspace);
        $foreignProject = CreateProject::run($otherWorkspace, $stranger, ['name' => 'Projet étranger']);
        CreateKnowledgePage::run($otherWorkspace, $stranger, [
            'title' => 'Page étrangère', 'body' => 'MARKER-ETRANGER : le corps étranger.', 'project_id' => $foreignProject->id,
        ]);
        app(WorkspaceContext::class)->set($workspace);

        $this->actingAs($owner)
            ->post(route('knowledge.export', ['project' => $foreignProject->id]))
            ->assertNotFound();

        $this->assertSame(0, KnowledgeExport::count(), 'No export request is recorded.');
    }

    // ── The request ──────────────────────────────────────────────────────

    public function test_export_creates_a_pending_request_snapshotting_the_pages_in_document_order(): void
    {
        [$owner, $workspace, $alpha] = $this->setupWorkspaceWithPages();

        $response = $this->actingAs($owner)->post(route('knowledge.export', ['project' => $alpha->id]));

        // Back to the knowledge index on the project scope, with the
        // confirmation flash the banner shows.
        $response->assertRedirect(route('knowledge.index', ['project' => $alpha->id]));
        $response->assertSessionHas('status', __('flash.knowledge_export.requested'));

        $export = KnowledgeExport::withoutWorkspaceScope()->sole();

        $this->assertSame($workspace->id, $export->workspace_id);
        $this->assertSame($alpha->id, $export->project_id);
        $this->assertSame($owner->id, $export->requested_by);
        $this->assertSame(KnowledgeExportStatus::Pending, $export->status, 'The request starts pending, jobs faked or not.');

        // The snapshot freezes the pages exactly in the document order the
        // renderer will consume: the trashed page and the pages of the other
        // scopes are left out.
        $expectedIds = array_map(
            fn (array $page): string => $page['id'],
            KnowledgeExportPages::of($alpha),
        );

        $this->assertSame($expectedIds, $export->page_ids);
        $this->assertCount(6, $export->page_ids);
        $this->assertSame(6, $export->sections_total);
        $this->assertSame(0, $export->sections_done);
        $this->assertNull($export->sections);
    }

    public function test_export_dispatches_one_render_job_per_page(): void
    {
        [$owner, , $alpha] = $this->setupWorkspaceWithPages();

        $this->actingAs($owner)->post(route('knowledge.export', ['project' => $alpha->id]));

        $exportId = KnowledgeExport::withoutWorkspaceScope()->sole()->id;

        $indices = [];
        Queue::assertPushed(RenderKnowledgeExportSection::class, 6);
        Queue::assertPushed(RenderKnowledgeExportSection::class, function (RenderKnowledgeExportSection $job) use ($exportId, &$indices): bool {
            $this->assertSame($exportId, $job->exportId);
            $indices[] = $job->index;

            return true;
        });

        sort($indices);
        $this->assertSame([0, 1, 2, 3, 4, 5], $indices, 'One job per snapshot page, indexed from zero.');
    }

    // ── The deduplication ────────────────────────────────────────────────

    public function test_a_second_request_while_an_export_is_active_creates_no_second_export(): void
    {
        [$owner, , $alpha] = $this->setupWorkspaceWithPages();

        $this->actingAs($owner)->post(route('knowledge.export', ['project' => $alpha->id]));

        $second = $this->actingAs($owner)->post(route('knowledge.export', ['project' => $alpha->id]));

        // Still exactly one request: the second answer points at it.
        $second->assertRedirect(route('knowledge.index', ['project' => $alpha->id]));
        $second->assertSessionHas('status', __('flash.knowledge_export.already_running'));

        $this->assertSame(1, KnowledgeExport::count());
        Queue::assertPushed(RenderKnowledgeExportSection::class, 6);
    }

    public function test_an_export_in_rendering_state_also_blocks_a_new_request(): void
    {
        [$owner, $workspace, $alpha] = $this->setupWorkspaceWithPages();

        KnowledgeExport::factory()->create([
            'workspace_id' => $workspace->id,
            'project_id' => $alpha->id,
            'requested_by' => $owner->id,
            'status' => 'rendering',
        ]);

        $this->actingAs($owner)
            ->post(route('knowledge.export', ['project' => $alpha->id]))
            ->assertSessionHas('status', __('flash.knowledge_export.already_running'));

        $this->assertSame(1, KnowledgeExport::count());
    }

    public function test_a_failed_export_does_not_block_a_new_request(): void
    {
        [$owner, $workspace, $alpha] = $this->setupWorkspaceWithPages();

        KnowledgeExport::factory()->failed()->create([
            'workspace_id' => $workspace->id,
            'project_id' => $alpha->id,
            'requested_by' => $owner->id,
        ]);

        $this->actingAs($owner)
            ->post(route('knowledge.export', ['project' => $alpha->id]))
            ->assertSessionHas('status', __('flash.knowledge_export.requested'));

        $this->assertSame(2, KnowledgeExport::count(), 'A settled export never blocks a new request.');
    }

    // ── The refusal ──────────────────────────────────────────────────────

    public function test_export_refuses_a_project_without_pages_with_a_localized_message(): void
    {
        [$owner, $workspace] = $this->setupWorkspaceWithPages();

        $empty = CreateProject::run($workspace, $owner, ['name' => 'Projet vide']);

        // Never a request without content: the refusal follows the standard
        // validation contract, so the form channel reads its message.
        $this->actingAs($owner)
            ->postJson(route('knowledge.export', ['project' => $empty->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['project']);

        $this->assertSame(
            "Ce projet ne contient encore aucune page de connaissance : il n'y a rien à exporter.",
            $this->actingAs($owner)->postJson(route('knowledge.export', ['project' => $empty->id]))->json('errors.project.0'),
        );

        $english = $this->memberOf($workspace, 'member', [$empty->id]);
        $english->update(['locale' => 'en']);

        $this->assertSame(
            'This project holds no knowledge page yet: there is nothing to export.',
            $this->actingAs($english)->postJson(route('knowledge.export', ['project' => $empty->id]))->json('errors.project.0'),
        );
    }

    public function test_export_refusal_of_a_project_whose_pages_are_all_in_the_trash(): void
    {
        [$owner, $workspace] = $this->setupWorkspaceWithPages();

        $project = CreateProject::run($workspace, $owner, ['name' => 'Projet vidé']);
        CreateKnowledgePage::run($workspace, $owner, ['title' => 'Partie', 'body' => 'Corps.', 'project_id' => $project->id])->delete();

        $this->actingAs($owner)
            ->postJson(route('knowledge.export', ['project' => $project->id]))
            ->assertStatus(422);

        $this->assertSame(0, KnowledgeExport::count());
    }

    // ── Cherry-picking ───────────────────────────────────────────────────

    /**
     * A page of a project by its title — the setup fixture keeps the titles
     * unique inside a project.
     */
    private function page(Project $project, string $title): KnowledgePage
    {
        return KnowledgePage::query()
            ->where('project_id', $project->getKey())
            ->where('title', $title)
            ->sole();
    }

    public function test_export_snapshots_a_cherry_picked_subset_in_document_order(): void
    {
        [$owner, , $alpha] = $this->setupWorkspaceWithPages();

        $response = $this->actingAs($owner)->postJson(route('knowledge.export', ['project' => $alpha->id]), [
            'pages' => [
                $this->page($alpha, 'Zèbre')->id,
                $this->page($alpha, 'Alpha')->id,
                $this->page($alpha, 'Milieu')->id,
                $this->page($alpha, 'Feuille')->id,
            ],
        ]);

        $response->assertRedirect(route('knowledge.index', ['project' => $alpha->id]));

        $export = KnowledgeExport::withoutWorkspaceScope()->sole();

        // The snapshot keeps the document order of the full export, narrowed
        // to the selection: Alpha before Milieu, Feuille right after Milieu,
        // Zèbre last — the request order never leaks into the document.
        $this->assertSame([
            $this->page($alpha, 'Alpha')->id,
            $this->page($alpha, 'Milieu')->id,
            $this->page($alpha, 'Feuille')->id,
            $this->page($alpha, 'Zèbre')->id,
        ], $export->page_ids);
        $this->assertSame(4, $export->sections_total);
        $this->assertSame(0, $export->sections_done);
        Queue::assertPushed(RenderKnowledgeExportSection::class, 4);
    }

    public function test_export_accepts_a_full_chain_selection(): void
    {
        [$owner, , $alpha] = $this->setupWorkspaceWithPages();

        $this->actingAs($owner)->postJson(route('knowledge.export', ['project' => $alpha->id]), [
            'pages' => [
                $this->page($alpha, 'Alpha')->id,
                $this->page($alpha, 'Milieu')->id,
                $this->page($alpha, 'Feuille')->id,
            ],
        ])->assertRedirect();

        $export = KnowledgeExport::withoutWorkspaceScope()->sole();

        $this->assertSame([
            $this->page($alpha, 'Alpha')->id,
            $this->page($alpha, 'Milieu')->id,
            $this->page($alpha, 'Feuille')->id,
        ], $export->page_ids);
        $this->assertSame(3, $export->sections_total);
    }

    public function test_export_refuses_a_sub_page_whose_parent_is_not_selected(): void
    {
        [$owner, $workspace, $alpha] = $this->setupWorkspaceWithPages();

        $response = $this->actingAs($owner)->postJson(route('knowledge.export', ['project' => $alpha->id]), [
            'pages' => [$this->page($alpha, 'Feuille')->id],
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors(['pages']);

        $this->assertSame(
            'Une sous-page ne peut pas être exportée sans sa page parente : sélectionne aussi les pages parentes concernées.',
            $response->json('errors.pages.0'),
        );

        $this->assertSame(0, KnowledgeExport::count(), 'No export request is recorded.');

        // The rule holds in the other locale too.
        $english = $this->memberOf($workspace, 'member', [$alpha->id]);
        $english->update(['locale' => 'en']);

        $this->assertSame(
            'A sub-page cannot be exported without its parent page: select the concerned parent pages too.',
            $this->actingAs($english)
                ->postJson(route('knowledge.export', ['project' => $alpha->id]), ['pages' => [$this->page($alpha, 'Feuille')->id]])
                ->json('errors.pages.0'),
        );
    }

    public function test_export_refuses_a_selection_missing_a_middle_ancestor(): void
    {
        [$owner, , $alpha] = $this->setupWorkspaceWithPages();

        // Feuille rides Milieu, which rides Alpha: picking the grandparent
        // without the parent is refused all the same.
        $this->actingAs($owner)->postJson(route('knowledge.export', ['project' => $alpha->id]), [
            'pages' => [
                $this->page($alpha, 'Alpha')->id,
                $this->page($alpha, 'Feuille')->id,
            ],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['pages']);

        $this->assertSame(0, KnowledgeExport::count(), 'No export request is recorded.');
    }

    public function test_export_refuses_pages_outside_the_project(): void
    {
        [$owner, $workspace, $alpha, , , $pageBeta] = $this->setupWorkspaceWithPages();

        // The page of another project of the same workspace.
        $this->actingAs($owner)->postJson(route('knowledge.export', ['project' => $alpha->id]), [
            'pages' => [$pageBeta->id],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['pages']);

        // A page of another workspace, out of reach by its id alone.
        $stranger = User::factory()->create();
        $otherWorkspace = CreateWorkspace::run($stranger, ['name' => 'Autre espace']);
        app(WorkspaceContext::class)->set($otherWorkspace);
        $foreignProject = CreateProject::run($otherWorkspace, $stranger, ['name' => 'Projet étranger']);
        $foreignPage = CreateKnowledgePage::run($otherWorkspace, $stranger, [
            'title' => 'Page étrangère', 'body' => 'MARKER-ETRANGER : le corps étranger.', 'project_id' => $foreignProject->id,
        ]);
        app(WorkspaceContext::class)->set($workspace);

        $this->actingAs($owner)->postJson(route('knowledge.export', ['project' => $alpha->id]), [
            'pages' => [$foreignPage->id],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['pages']);

        // An id that matches no page at all.
        $this->actingAs($owner)->postJson(route('knowledge.export', ['project' => $alpha->id]), [
            'pages' => ['01HXYPAGE0000000000000000Z'],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['pages']);

        $this->assertSame(0, KnowledgeExport::count(), 'No export request is recorded.');
    }

    public function test_export_refuses_an_empty_selection(): void
    {
        [$owner, , $alpha] = $this->setupWorkspaceWithPages();

        $response = $this->actingAs($owner)->postJson(route('knowledge.export', ['project' => $alpha->id]), [
            'pages' => [],
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors(['pages']);

        $this->assertSame(
            'Sélectionne au moins une page à embarquer dans le PDF.',
            $response->json('errors.pages.0'),
        );

        $this->assertSame(0, KnowledgeExport::count(), 'No export request is recorded.');
    }

    public function test_export_deduplicates_the_selected_pages(): void
    {
        [$owner, , $alpha] = $this->setupWorkspaceWithPages();

        $alphaId = $this->page($alpha, 'Alpha')->id;

        $this->actingAs($owner)->postJson(route('knowledge.export', ['project' => $alpha->id]), [
            'pages' => [$alphaId, $alphaId],
        ])->assertRedirect();

        $export = KnowledgeExport::withoutWorkspaceScope()->sole();

        $this->assertSame([$alphaId], $export->page_ids, 'A twice-selected page ships once.');
        $this->assertSame(1, $export->sections_total);
        Queue::assertPushed(RenderKnowledgeExportSection::class, 1);
    }

    public function test_export_accepts_a_page_whose_parent_sits_in_the_trash(): void
    {
        [$owner, $workspace, $alpha] = $this->setupWorkspaceWithPages();

        // A trashed page with children cannot go through the trash action
        // (it refuses), so the parent is trashed at the model level: the
        // child reads at the root level, like the document rendered in one
        // piece — and the selection follows the same rule.
        $parent = CreateKnowledgePage::run($workspace, $owner, [
            'title' => 'Parent corbeillé', 'body' => 'Corps du parent.', 'project_id' => $alpha->id,
        ]);
        $child = CreateKnowledgePage::run($workspace, $owner, [
            'title' => 'Enfant orphelin', 'body' => 'Corps de l\'enfant.', 'project_id' => $alpha->id, 'parent_id' => $parent->id,
        ]);
        $parent->delete();

        $this->actingAs($owner)->postJson(route('knowledge.export', ['project' => $alpha->id]), [
            'pages' => [$child->id],
        ])->assertRedirect();

        $export = KnowledgeExport::withoutWorkspaceScope()->sole();

        $this->assertSame([$child->id], $export->page_ids, 'The orphaned child ships on its own, at the root level.');
    }

    public function test_export_refuses_a_malformed_pages_payload(): void
    {
        [$owner, , $alpha] = $this->setupWorkspaceWithPages();

        // Not a list at all.
        $this->actingAs($owner)->postJson(route('knowledge.export', ['project' => $alpha->id]), [
            'pages' => 'Alpha',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['pages']);

        // A list of non-ULID values.
        $this->actingAs($owner)->postJson(route('knowledge.export', ['project' => $alpha->id]), [
            'pages' => [123],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['pages.0']);
    }
}
