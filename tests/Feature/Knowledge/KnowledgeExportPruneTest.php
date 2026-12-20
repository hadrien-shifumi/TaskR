<?php

namespace Tests\Feature\Knowledge;

use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Enums\KnowledgeExportStatus;
use App\Models\KnowledgeExport;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The scheduled purge of the knowledge exports (`knowledge:prune-exports`):
 * ready exports past their retention and failed exports past theirs leave
 * with their file and their record, exports stuck in an active state for
 * more than a day are failed so the project stops being blocked, and the
 * orphan chunk folders nobody claims anymore are cleaned — without ever
 * touching a recent artifact or another workspace's exports.
 */
class KnowledgeExportPruneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('tmp');
    }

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

    /**
     * A ready export whose merged PDF sits on the private disk, requested
     * at the given age before now.
     */
    private function readyExport(User $owner, Project $project, Carbon $requestedAt): KnowledgeExport
    {
        $export = KnowledgeExport::factory()->ready()->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
            'requested_by' => $owner->id,
        ]);
        $export->created_at = $requestedAt;
        $export->save();

        Storage::disk('local')->put((string) $export->file_path, '%PDF-1.7 merged content');

        return $export;
    }

    /**
     * A failed export requested at the given age before now.
     */
    private function failedExport(User $owner, Project $project, Carbon $requestedAt): KnowledgeExport
    {
        $export = KnowledgeExport::factory()->failed()->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
            'requested_by' => $owner->id,
        ]);
        $export->created_at = $requestedAt;
        $export->save();

        return $export;
    }

    /**
     * An export stuck in an active state (pending or rendering), with its
     * scratch chunks on the tmp disk, requested at the given age.
     */
    private function staleActiveExport(
        User $owner,
        Project $project,
        KnowledgeExportStatus $status,
        Carbon $requestedAt,
        bool $withChunks = true,
    ): KnowledgeExport {
        $export = KnowledgeExport::factory()->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
            'requested_by' => $owner->id,
            'status' => $status,
            'page_ids' => ['01HPAGE'],
            'sections_total' => 1,
        ]);
        $export->created_at = $requestedAt;
        $export->save();

        if ($withChunks) {
            Storage::disk('tmp')->put('knowledge-exports/'.$export->id.'/0.pdf', '%PDF-1.7 chunk');
        }

        return $export;
    }

    /**
     * An orphan chunk folder on the tmp disk: a directory named after an
     * export id that no record claims, whose newest file dates back to the
     * given age.
     */
    private function orphanChunks(string $exportId, int $ageHours): void
    {
        Storage::disk('tmp')->put("knowledge-exports/{$exportId}/0.pdf", '%PDF-1.7 chunk');

        $directory = Storage::disk('tmp')->path('knowledge-exports/'.$exportId);
        touch($directory.'/0.pdf', Carbon::now()->subHours($ageHours)->getTimestamp());
    }

    public function test_ready_exports_past_the_retention_are_deleted_with_their_file(): void
    {
        [$owner, , $project] = $this->setupProject();
        $export = $this->readyExport($owner, $project, Carbon::now()->subDays(7)->subSecond());

        $this->artisan('knowledge:prune-exports')->assertSuccessful();

        $this->assertDatabaseMissing('knowledge_exports', ['id' => $export->id]);
        Storage::disk('local')->assertMissing((string) $export->file_path);
    }

    public function test_ready_exports_at_the_retention_boundary_are_kept(): void
    {
        [$owner, , $project] = $this->setupProject();
        $export = $this->readyExport($owner, $project, Carbon::now()->subDays(7)->addSecond());

        $this->artisan('knowledge:prune-exports')->assertSuccessful();

        $this->assertDatabaseHas('knowledge_exports', ['id' => $export->id]);
        Storage::disk('local')->assertExists((string) $export->file_path);
    }

    public function test_failed_exports_past_48h_are_deleted(): void
    {
        [$owner, , $project] = $this->setupProject();
        $export = $this->failedExport($owner, $project, Carbon::now()->subHours(48)->subSecond());

        $this->artisan('knowledge:prune-exports')->assertSuccessful();

        $this->assertDatabaseMissing('knowledge_exports', ['id' => $export->id]);
    }

    public function test_failed_exports_at_the_48h_boundary_are_kept(): void
    {
        [$owner, , $project] = $this->setupProject();
        $export = $this->failedExport($owner, $project, Carbon::now()->subHours(48)->addSecond());

        $this->artisan('knowledge:prune-exports')->assertSuccessful();

        $this->assertDatabaseHas('knowledge_exports', ['id' => $export->id]);
    }

    public function test_the_retention_windows_follow_the_configuration(): void
    {
        config()->set('knowledge.export.retention_days', 1);
        config()->set('knowledge.export.failed_retention_hours', 2);

        [$owner, , $project] = $this->setupProject();
        $oldReady = $this->readyExport($owner, $project, Carbon::now()->subDays(1)->subSecond());
        $freshReady = $this->readyExport($owner, $project, Carbon::now()->subHours(6));
        $oldFailed = $this->failedExport($owner, $project, Carbon::now()->subHours(2)->subSecond());
        $freshFailed = $this->failedExport($owner, $project, Carbon::now()->subMinutes(30));

        $this->artisan('knowledge:prune-exports')->assertSuccessful();

        $this->assertDatabaseMissing('knowledge_exports', ['id' => $oldReady->id]);
        $this->assertDatabaseHas('knowledge_exports', ['id' => $freshReady->id]);
        $this->assertDatabaseMissing('knowledge_exports', ['id' => $oldFailed->id]);
        $this->assertDatabaseHas('knowledge_exports', ['id' => $freshFailed->id]);
    }

    public function test_a_ready_export_without_a_file_is_purged_without_error(): void
    {
        [$owner, , $project] = $this->setupProject();
        // The factory sets the path but never writes the file: the purge
        // must not stumble on the missing artifact.
        $export = KnowledgeExport::factory()->ready()->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
            'requested_by' => $owner->id,
        ]);
        $export->created_at = Carbon::now()->subDays(8);
        $export->save();

        $this->artisan('knowledge:prune-exports')->assertSuccessful();

        $this->assertDatabaseMissing('knowledge_exports', ['id' => $export->id]);
    }

    public function test_stale_active_exports_are_marked_failed_and_lose_their_chunks(): void
    {
        [$owner, , $project] = $this->setupProject();
        $pending = $this->staleActiveExport($owner, $project, KnowledgeExportStatus::Pending, Carbon::now()->subHours(24)->subSecond());
        $rendering = $this->staleActiveExport($owner, $project, KnowledgeExportStatus::Rendering, Carbon::now()->subHours(30));

        $this->artisan('knowledge:prune-exports')->assertSuccessful();

        foreach ([$pending, $rendering] as $export) {
            $export->refresh();
            $this->assertSame(KnowledgeExportStatus::Failed, $export->status);
            $this->assertSame('Export interrompu : aucune progression depuis plus de 24 heures.', $export->error);
            Storage::disk('tmp')->assertMissing('knowledge-exports/'.$export->id.'/0.pdf');
        }
    }

    public function test_recent_active_exports_are_left_untouched(): void
    {
        [$owner, , $project] = $this->setupProject();
        $pending = $this->staleActiveExport($owner, $project, KnowledgeExportStatus::Pending, Carbon::now()->subHours(24)->addSecond());
        $rendering = $this->staleActiveExport($owner, $project, KnowledgeExportStatus::Rendering, Carbon::now()->subHours(2));

        $this->artisan('knowledge:prune-exports')->assertSuccessful();

        foreach ([$pending, $rendering] as $export) {
            $export->refresh();
            $this->assertNotSame(KnowledgeExportStatus::Failed, $export->status);
            $this->assertNull($export->error);
        }
        Storage::disk('tmp')->assertExists('knowledge-exports/'.$pending->id.'/0.pdf');
        Storage::disk('tmp')->assertExists('knowledge-exports/'.$rendering->id.'/0.pdf');
    }

    public function test_a_long_stale_export_is_marked_failed_then_purged_in_the_same_run(): void
    {
        [$owner, , $project] = $this->setupProject();
        // Older than the 24h stale window AND than the 48h failed retention:
        // unblocked then swept away in the same pass.
        $export = $this->staleActiveExport($owner, $project, KnowledgeExportStatus::Pending, Carbon::now()->subHours(73));

        $this->artisan('knowledge:prune-exports')->assertSuccessful();

        $this->assertDatabaseMissing('knowledge_exports', ['id' => $export->id]);
        Storage::disk('tmp')->assertMissing('knowledge-exports/'.$export->id.'/0.pdf');
    }

    public function test_orphan_chunks_older_than_24h_are_removed(): void
    {
        $this->setupProject();
        $this->orphanChunks('01HORPHAN0000000000000000', 25);

        $this->artisan('knowledge:prune-exports')->assertSuccessful();

        Storage::disk('tmp')->assertMissing('knowledge-exports/01HORPHAN0000000000000000/0.pdf');
    }

    public function test_recent_orphan_chunks_are_kept(): void
    {
        $this->setupProject();
        $this->orphanChunks('01HORPHAN0000000000000000', 23);

        $this->artisan('knowledge:prune-exports')->assertSuccessful();

        Storage::disk('tmp')->assertExists('knowledge-exports/01HORPHAN0000000000000000/0.pdf');
    }

    public function test_chunks_of_a_live_export_are_kept(): void
    {
        [$owner, , $project] = $this->setupProject();
        // A rendering export with recent chunks — and chunks written before
        // the export record appeared are never swept while the export lives.
        $rendering = $this->staleActiveExport($owner, $project, KnowledgeExportStatus::Rendering, Carbon::now()->subMinutes(5));
        $this->orphanChunks($rendering->id, 25);

        $this->artisan('knowledge:prune-exports')->assertSuccessful();

        $rendering->refresh();
        $this->assertSame(KnowledgeExportStatus::Rendering, $rendering->status);
        Storage::disk('tmp')->assertExists('knowledge-exports/'.$rendering->id.'/0.pdf');
    }

    public function test_dry_run_leaves_everything_in_place(): void
    {
        [$owner, , $project] = $this->setupProject();
        $ready = $this->readyExport($owner, $project, Carbon::now()->subDays(8));
        $failed = $this->failedExport($owner, $project, Carbon::now()->subHours(50));
        $stale = $this->staleActiveExport($owner, $project, KnowledgeExportStatus::Pending, Carbon::now()->subHours(30));
        $this->orphanChunks('01HORPHAN0000000000000000', 25);

        $this->artisan('knowledge:prune-exports', ['--dry-run' => true])->assertSuccessful();

        $this->assertDatabaseHas('knowledge_exports', ['id' => $ready->id]);
        $this->assertDatabaseHas('knowledge_exports', ['id' => $failed->id]);
        $stale->refresh();
        $this->assertSame(KnowledgeExportStatus::Pending, $stale->status);
        Storage::disk('local')->assertExists((string) $ready->file_path);
        Storage::disk('tmp')->assertExists('knowledge-exports/'.$stale->id.'/0.pdf');
        Storage::disk('tmp')->assertExists('knowledge-exports/01HORPHAN0000000000000000/0.pdf');
    }

    public function test_all_workspaces_are_processed(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();
        $export = $this->readyExport($owner, $project, Carbon::now()->subDays(8));

        // A second workspace, built under its own context then left behind:
        // the command must not depend on the current workspace.
        $otherOwner = User::factory()->create();
        $otherWorkspace = CreateWorkspace::run($otherOwner, ['name' => 'Ailleurs']);
        app(WorkspaceContext::class)->set($otherWorkspace);
        $otherProject = CreateProject::run($otherWorkspace, $otherOwner, ['name' => 'Projet voisin']);
        $otherExport = $this->readyExport($otherOwner, $otherProject, Carbon::now()->subDays(8));
        app(WorkspaceContext::class)->set($workspace);

        $this->artisan('knowledge:prune-exports')->assertSuccessful();

        $this->assertDatabaseMissing('knowledge_exports', ['id' => $export->id]);
        $this->assertDatabaseMissing('knowledge_exports', ['id' => $otherExport->id]);
    }

    public function test_the_command_is_scheduled_daily_at_0330(): void
    {
        $events = collect(Schedule::events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'knowledge:prune-exports'));

        $this->assertCount(1, $events);
        $this->assertSame('30 3 * * *', $events->first()->expression);
    }
}
