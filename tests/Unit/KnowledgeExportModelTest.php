<?php

namespace Tests\Unit;

use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Enums\KnowledgeExportStatus;
use App\Models\KnowledgeExport;
use App\Models\Project;
use App\Models\User;
use App\Support\WorkspaceContext;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class KnowledgeExportModelTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: Project}
     */
    private function setupProject(): array
    {
        $owner = User::factory()->create();
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($workspace);
        $project = CreateProject::run($workspace, $owner, ['name' => 'Site vitrine']);

        return [$owner, $project];
    }

    private function createExport(User $owner, Project $project): KnowledgeExport
    {
        return KnowledgeExport::factory()->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
            'requested_by' => $owner->id,
            'page_ids' => ['01HB0PAGE1', '01HB0PAGE2'],
        ]);
    }

    public function test_identifier_is_a_ulid(): void
    {
        [$owner, $project] = $this->setupProject();
        $export = $this->createExport($owner, $project);

        $this->assertTrue(Str::isUlid($export->id));
    }

    public function test_status_is_cast_to_enum_and_defaults_to_pending(): void
    {
        [$owner, $project] = $this->setupProject();

        $export = KnowledgeExport::create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
            'requested_by' => $owner->id,
            'page_ids' => [],
        ]);

        $this->assertDatabaseHas('knowledge_exports', [
            'id' => $export->id,
            'status' => KnowledgeExportStatus::Pending->value,
        ]);

        $fresh = KnowledgeExport::query()->findOrFail($export->id);

        $this->assertInstanceOf(KnowledgeExportStatus::class, $fresh->status);
        $this->assertSame(KnowledgeExportStatus::Pending, $fresh->status);
    }

    public function test_status_round_trips_every_case(): void
    {
        [$owner, $project] = $this->setupProject();
        $export = $this->createExport($owner, $project);

        foreach (KnowledgeExportStatus::cases() as $status) {
            $export->update(['status' => $status]);

            $fresh = KnowledgeExport::query()->findOrFail($export->id);

            $this->assertSame($status, $fresh->status);
            $this->assertSame($status->value, $fresh->getRawOriginal('status'));
        }
    }

    public function test_page_ids_are_cast_to_array(): void
    {
        [$owner, $project] = $this->setupProject();
        $export = $this->createExport($owner, $project);

        $fresh = KnowledgeExport::query()->findOrFail($export->id);

        $this->assertSame(['01HB0PAGE1', '01HB0PAGE2'], $fresh->page_ids);
    }

    public function test_sections_are_cast_to_array_and_accept_null(): void
    {
        [$owner, $project] = $this->setupProject();

        $sections = [
            [
                'index' => 0,
                'pageId' => '01HB0PAGE1',
                'pageCount' => 3,
                'anchors' => ['01HB0PAGE1' => 'heading-1'],
            ],
        ];

        $export = $this->createExport($owner, $project);
        $export->update(['sections' => $sections]);

        $fresh = KnowledgeExport::query()->findOrFail($export->id);

        $this->assertIsArray($fresh->sections);
        $this->assertSame($sections, $fresh->sections);

        $withoutMetrics = KnowledgeExport::factory()->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
        ]);

        $this->assertNull(KnowledgeExport::query()->findOrFail($withoutMetrics->id)->sections);
    }

    public function test_relations_resolve_workspace_project_and_requester(): void
    {
        [$owner, $project] = $this->setupProject();
        $export = $this->createExport($owner, $project);

        $this->assertSame($project->workspace_id, $export->workspace->id);
        $this->assertSame($project->id, $export->project->id);
        $this->assertSame($owner->id, $export->requestedBy->id);
    }

    public function test_factory_ready_and_failed_states(): void
    {
        [$owner, $project] = $this->setupProject();

        // The snapshot travels through a factory state: state closures read
        // the build-time attributes, not the create() overrides.
        $ready = KnowledgeExport::factory()
            ->state(['page_ids' => ['01HB0PAGE1']])
            ->ready()
            ->create([
                'workspace_id' => $project->workspace_id,
                'project_id' => $project->id,
            ]);

        $this->assertSame(KnowledgeExportStatus::Ready, $ready->status);
        $this->assertSame(['01HB0PAGE1'], $ready->page_ids);
        $this->assertNotNull($ready->file_path);
        $this->assertGreaterThan(0, $ready->file_size);
        $this->assertSame(1, $ready->page_count);

        $failed = KnowledgeExport::factory()->failed('Section 3 crashed')->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
        ]);

        $this->assertSame(KnowledgeExportStatus::Failed, $failed->status);
        $this->assertSame('Section 3 crashed', $failed->error);
    }

    public function test_factory_ready_path_sits_under_the_workspace(): void
    {
        [$owner, $project] = $this->setupProject();

        $ready = KnowledgeExport::factory()->ready()->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
        ]);

        // Stored the way the merge job stores: under the export's own
        // workspace, named after the export.
        $this->assertSame("knowledge-exports/{$project->workspace_id}/{$ready->id}.pdf", $ready->file_path);
        $this->assertDatabaseHas('knowledge_exports', ['id' => $ready->id, 'file_path' => $ready->file_path]);

        // The same shape whatever the workspace.
        $anonymous = KnowledgeExport::factory()->ready()->create();

        $this->assertSame("knowledge-exports/{$anonymous->workspace_id}/{$anonymous->id}.pdf", $anonymous->file_path);
    }

    public function test_model_does_not_use_soft_deletes(): void
    {
        $this->assertNotContains(
            SoftDeletes::class,
            class_uses_recursive(KnowledgeExport::class),
        );
    }
}
