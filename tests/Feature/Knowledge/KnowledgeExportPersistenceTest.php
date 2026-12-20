<?php

namespace Tests\Feature\Knowledge;

use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Models\KnowledgeExport;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The persistence contract of the knowledge export requests: table shape,
 * composite indexes, cascade deletions, workspace isolation and the
 * anonymous requester.
 */
class KnowledgeExportPersistenceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: Workspace, 2: Project}
     */
    private function setupProject(): array
    {
        $owner = User::factory()->create();
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($workspace);
        $project = CreateProject::run($workspace, $owner, ['name' => 'Site vitrine']);

        return [$owner, $workspace, $project];
    }

    private function createExport(User $owner, Project $project): KnowledgeExport
    {
        return KnowledgeExport::factory()->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
            'requested_by' => $owner->id,
            'page_ids' => ['01HB0PAGE1'],
        ]);
    }

    public function test_knowledge_exports_table_carries_the_expected_columns(): void
    {
        $columns = Schema::getColumnListing('knowledge_exports');

        $this->assertSame([
            'id',
            'workspace_id',
            'project_id',
            'requested_by',
            'status',
            'error',
            'page_ids',
            'sections_total',
            'sections_done',
            'sections',
            'page_count',
            'file_size',
            'file_path',
            'created_at',
            'updated_at',
        ], $columns);
    }

    public function test_expected_indexes_exist(): void
    {
        // Portable across drivers (sqlite and PostgreSQL), unlike the
        // sqlite_master query of the AuditEventTest precedent.
        $indexes = collect(Schema::getIndexListing('knowledge_exports'));

        // Project exports list, most recent first.
        $this->assertTrue($indexes->contains('knowledge_exports_workspace_id_project_id_created_at_index'));
        // Dedup lookup for the "one active export per project" check.
        $this->assertTrue($indexes->contains('knowledge_exports_project_id_status_index'));
        // Scheduled purge by status and age.
        $this->assertTrue($indexes->contains('knowledge_exports_status_created_at_index'));
    }

    public function test_deleting_the_workspace_or_project_deletes_the_export(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();

        $byProject = $this->createExport($owner, $project);
        $byWorkspace = $this->createExport($owner, $project);

        $project->delete();

        $this->assertDatabaseMissing('knowledge_exports', ['id' => $byProject->id]);

        $workspace->delete();

        $this->assertDatabaseMissing('knowledge_exports', ['id' => $byWorkspace->id]);
    }

    public function test_export_of_another_workspace_is_invisible_and_local_is_visible(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();

        $otherOwner = User::factory()->create();
        $otherWorkspace = CreateWorkspace::run($otherOwner, ['name' => 'Autre espace']);
        $otherProject = CreateProject::run($otherWorkspace, $otherOwner, ['name' => 'Projet étranger']);

        $foreignExport = KnowledgeExport::factory()->create([
            'workspace_id' => $otherWorkspace->id,
            'project_id' => $otherProject->id,
            'requested_by' => $otherOwner->id,
            'page_ids' => [],
        ]);

        $localExport = $this->createExport($owner, $project);

        // The current workspace context still points at the first workspace.
        $this->assertSame(1, KnowledgeExport::count());
        $this->assertSame($localExport->id, KnowledgeExport::first()->id);
        $this->assertNull(KnowledgeExport::query()->find($foreignExport->id));
        $this->assertTrue(KnowledgeExport::withoutWorkspaceScope()->whereKey($foreignExport->id)->exists());
    }

    public function test_export_survives_the_requester_being_deleted(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();
        $export = $this->createExport($owner, $project);

        $owner->delete();

        $fresh = KnowledgeExport::query()->findOrFail($export->id);

        $this->assertNull($fresh->requested_by);
        $this->assertNull($fresh->requestedBy);
        $this->assertDatabaseHas('knowledge_exports', ['id' => $export->id]);
    }
}
