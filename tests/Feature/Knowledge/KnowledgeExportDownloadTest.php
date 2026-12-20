<?php

namespace Tests\Feature\Knowledge;

use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Enums\KnowledgeExportStatus;
use App\Models\KnowledgeExport;
use App\Models\Membership;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The download of a stored knowledge export: a ready export streams its
 * PDF from the private disk as a dated attachment, while anything else —
 * another workspace's export, a project out of the reader's perimeter, an
 * export still running or failed, a file gone from the disk — answers the
 * same refusal as an unknown resource.
 */
class KnowledgeExportDownloadTest extends TestCase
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
        $owner = User::factory()->create();
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($workspace);
        $project = CreateProject::run($workspace, $owner, ['name' => 'Site vitrine']);

        return [$owner, $workspace, $project];
    }

    /**
     * A ready export whose merged PDF sits on the private disk, requested
     * on a fixed date so the downloaded name is predictable.
     */
    private function createReadyExport(User $owner, Project $project): KnowledgeExport
    {
        $export = KnowledgeExport::factory()->ready()->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
            'requested_by' => $owner->id,
            'page_ids' => ['01HPAGE'],
            'sections_total' => 1,
        ]);

        $export->created_at = Carbon::parse('2026-03-05 14:30:00');
        $export->save();

        Storage::disk('local')->put($export->file_path, '%PDF-1.7 merged content');

        return $export;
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

    public function test_a_ready_export_streams_the_pdf_as_a_dated_attachment(): void
    {
        [$owner, , $project] = $this->setupProject();
        $export = $this->createReadyExport($owner, $project);

        $response = $this->actingAs($owner)
            ->get(route('knowledge.export.download', ['export' => $export->id]));

        $response->assertOk();
        $this->assertSame('%PDF-1.7 merged content', $response->streamedContent());
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringStartsWith('attachment', $disposition);
        $this->assertStringContainsString('base-connaissance-site-vitrine-2026-03-05.pdf', $disposition);
    }

    public function test_the_download_is_refused_for_an_export_of_another_workspace(): void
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
        $foreignExport = $this->createReadyExport($foreignOwner, $foreignProject);

        $this->actingAs($owner)
            ->get(route('knowledge.export.download', ['export' => $foreignExport->id]))
            ->assertNotFound();

        Storage::disk('local')->assertExists((string) $foreignExport->file_path);
    }

    public function test_the_download_is_refused_outside_the_project_perimeter(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();
        $export = $this->createReadyExport($owner, $project);
        $member = $this->memberOf($workspace, 'member');
        $guest = $this->memberOf($workspace, 'guest');

        $this->actingAs($member)
            ->get(route('knowledge.export.download', ['export' => $export->id]))
            ->assertNotFound();

        $this->actingAs($guest)
            ->get(route('knowledge.export.download', ['export' => $export->id]))
            ->assertNotFound();
    }

    public function test_the_download_is_refused_while_the_export_is_not_ready(): void
    {
        [$owner, , $project] = $this->setupProject();

        foreach ([KnowledgeExportStatus::Pending, KnowledgeExportStatus::Rendering, KnowledgeExportStatus::Failed] as $status) {
            $export = KnowledgeExport::factory()->create([
                'workspace_id' => $project->workspace_id,
                'project_id' => $project->id,
                'requested_by' => $owner->id,
                'status' => $status,
                'error' => $status === KnowledgeExportStatus::Failed ? 'Section 2 : boom.' : null,
            ]);

            $this->actingAs($owner)
                ->get(route('knowledge.export.download', ['export' => $export->id]))
                ->assertNotFound();

            $this->assertDatabaseHas('knowledge_exports', [
                'id' => $export->id,
                'status' => $status->value,
            ]);
        }
    }

    public function test_a_missing_file_marks_the_export_failed_and_answers_404(): void
    {
        [$owner, , $project] = $this->setupProject();

        // A ready export whose file vanished from the private disk.
        $lost = KnowledgeExport::factory()->ready()->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
            'requested_by' => $owner->id,
        ]);

        $this->actingAs($owner)
            ->get(route('knowledge.export.download', ['export' => $lost->id]))
            ->assertNotFound();

        $lost->refresh();
        $this->assertSame(KnowledgeExportStatus::Failed, $lost->status);
        $this->assertStringContainsString($lost->id, (string) $lost->error);

        // A non-ready export without a file is never flipped by a download.
        $pending = KnowledgeExport::factory()->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
            'requested_by' => $owner->id,
        ]);

        $this->actingAs($owner)
            ->get(route('knowledge.export.download', ['export' => $pending->id]))
            ->assertNotFound();

        $pending->refresh();
        $this->assertSame(KnowledgeExportStatus::Pending, $pending->status);
        $this->assertNull($pending->error);
    }
}
