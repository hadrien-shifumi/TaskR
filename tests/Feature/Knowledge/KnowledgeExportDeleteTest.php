<?php

namespace Tests\Feature\Knowledge;

use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Enums\KnowledgeExportStatus;
use App\Jobs\GlueKnowledgeExport;
use App\Jobs\RenderKnowledgeExportSection;
use App\Models\KnowledgeExport;
use App\Models\Membership;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;
use App\Models\Workspace;
use App\Support\PdfRenderer;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * The deletion of a knowledge export: the stored file and the scratch
 * chunks go away with the record, whatever the status was, and the jobs
 * still in flight become harmless no-ops. Anyone out of the project
 * perimeter — or facing another workspace's export — gets the same
 * refusal as an unknown resource.
 */
class KnowledgeExportDeleteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('tmp');
        $this->app->setLocale('fr');
    }

    /**
     * @return array{0: User, 1: Workspace, 2: Project}
     */
    private function setupProject(): array
    {
        $owner = User::factory()->create(['locale' => 'fr']);
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($workspace);
        $project = CreateProject::run($workspace, $owner, ['name' => 'Site vitrine']);

        return [$owner, $workspace, $project];
    }

    private function createExport(User $owner, Project $project, KnowledgeExportStatus $status): KnowledgeExport
    {
        return KnowledgeExport::factory()->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
            'requested_by' => $owner->id,
            'status' => $status,
            'page_ids' => ['01HPAGE'],
            'sections_total' => 1,
        ]);
    }

    /**
     * A member (or guest) of the workspace, on the given project teams.
     *
     * @param  list<string>  $teamProjectIds
     */
    private function memberOf(Workspace $workspace, string $role, array $teamProjectIds = []): User
    {
        $user = User::factory()->create();
        Membership::create(['user_id' => $user->id, 'workspace_id' => $workspace->id, 'role' => $role]);

        foreach ($teamProjectIds as $projectId) {
            ProjectMember::create(['project_id' => $projectId, 'user_id' => $user->id, 'role' => 'member']);
        }

        return $user;
    }

    public function test_deleting_a_ready_export_removes_the_file_and_the_record(): void
    {
        [$owner, , $project] = $this->setupProject();
        $export = KnowledgeExport::factory()->ready()->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
            'requested_by' => $owner->id,
        ]);
        Storage::disk('local')->put((string) $export->file_path, '%PDF-1.7 merged content');

        $response = $this->actingAs($owner)
            ->delete(route('knowledge.export.delete', ['export' => $export->id]));

        $response->assertRedirect(route('knowledge.index', ['project' => $project->id]));
        $response->assertSessionHas('status', 'Export PDF supprimé.');

        Storage::disk('local')->assertMissing((string) $export->file_path);
        $this->assertDatabaseMissing('knowledge_exports', ['id' => $export->id]);
    }

    public function test_deleting_a_running_export_removes_its_chunks_and_leaves_the_jobs_harmless(): void
    {
        [$owner, , $project] = $this->setupProject();
        $export = $this->createExport($owner, $project, KnowledgeExportStatus::Rendering);
        $chunks = 'knowledge-exports/'.$export->id;
        Storage::disk('tmp')->put($chunks.'/0.pdf', '%PDF-1.7 chunk');

        $this->actingAs($owner)
            ->delete(route('knowledge.export.delete', ['export' => $export->id]));

        Storage::disk('tmp')->assertMissing($chunks.'/0.pdf');
        $this->assertDatabaseMissing('knowledge_exports', ['id' => $export->id]);

        // The queued jobs for the deleted export answer nothing and
        // recreate no artifact.
        (new RenderKnowledgeExportSection($export->id, 0))->handle(new PdfRenderer);
        (new GlueKnowledgeExport($export->id))->handle(new PdfRenderer);
        (new GlueKnowledgeExport($export->id))->failed(new RuntimeException('boom'));

        Storage::disk('tmp')->assertMissing($chunks.'/0.pdf');
        $this->assertDatabaseMissing('knowledge_exports', ['id' => $export->id]);
    }

    public function test_the_delete_is_refused_for_an_export_of_another_workspace(): void
    {
        [$owner, $workspace] = $this->setupProject();

        $foreignOwner = User::factory()->create();
        $foreignWorkspace = CreateWorkspace::run($foreignOwner, ['name' => 'Ailleurs']);
        // The foreign project is created under the foreign context: the
        // workspace of a creation is auto-filled from the context, so the
        // context has to move while the foreign fixtures are built.
        app(WorkspaceContext::class)->set($foreignWorkspace);
        $foreignProject = CreateProject::run($foreignWorkspace, $foreignOwner, ['name' => 'Projet voisin']);
        app(WorkspaceContext::class)->set($workspace);
        $foreignExport = KnowledgeExport::factory()->ready()->create([
            'workspace_id' => $foreignProject->workspace_id,
            'project_id' => $foreignProject->id,
            'requested_by' => $foreignOwner->id,
        ]);
        Storage::disk('local')->put((string) $foreignExport->file_path, '%PDF-1.7 merged content');

        $this->actingAs($owner)
            ->delete(route('knowledge.export.delete', ['export' => $foreignExport->id]))
            ->assertNotFound();

        Storage::disk('local')->assertExists((string) $foreignExport->file_path);
        $this->assertDatabaseHas('knowledge_exports', ['id' => $foreignExport->id]);
    }

    public function test_the_delete_is_refused_outside_the_project_perimeter(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();
        $export = KnowledgeExport::factory()->ready()->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
            'requested_by' => $owner->id,
        ]);
        Storage::disk('local')->put((string) $export->file_path, '%PDF-1.7 merged content');
        $member = $this->memberOf($workspace, 'member');
        $guest = $this->memberOf($workspace, 'guest');

        $this->actingAs($member)
            ->delete(route('knowledge.export.delete', ['export' => $export->id]))
            ->assertNotFound();

        $this->actingAs($guest)
            ->delete(route('knowledge.export.delete', ['export' => $export->id]))
            ->assertNotFound();

        Storage::disk('local')->assertExists((string) $export->file_path);
        $this->assertDatabaseHas('knowledge_exports', ['id' => $export->id]);
    }
}
