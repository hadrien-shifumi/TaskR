<?php

namespace Tests\Feature\Knowledge;

use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Enums\KnowledgeExportStatus;
use App\Jobs\GlueKnowledgeExport;
use App\Jobs\RenderKnowledgeExportSection;
use App\Models\KnowledgeExport;
use App\Models\KnowledgePage;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Support\PdfRenderer;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\PdfText;
use Tests\TestCase;

/**
 * The queued rendering of one knowledge export section: each page of the
 * snapshot becomes a PDF chunk on the tmp disk, the metrics are recorded
 * under lock (no lost update, no double count), the merge job is
 * dispatched exactly once by the job that completes the snapshot, and a
 * definitive failure marks the export failed with a readable message.
 */
class RenderKnowledgeExportSectionTest extends TestCase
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

    private function createPage(Project $project, string $title, string $body, ?string $parentId = null): KnowledgePage
    {
        return KnowledgePage::factory()->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
            'parent_id' => $parentId,
            'title' => $title,
            'body' => $body,
        ]);
    }

    /**
     * @param  array<int, string>  $pageIds
     */
    private function createExport(Project $project, array $pageIds): KnowledgeExport
    {
        return KnowledgeExport::factory()->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
            'page_ids' => $pageIds,
            'sections_total' => count($pageIds),
        ]);
    }

    private function runSection(KnowledgeExport $export, int $index): void
    {
        (new RenderKnowledgeExportSection($export->id, $index))->handle(new PdfRenderer);
    }

    private function chunkPath(string $exportId, int $index): string
    {
        return "knowledge-exports/{$exportId}/{$index}.pdf";
    }

    /**
     * @return list<string> the chunk's sheets
     */
    private function chunkSheets(string $exportId, int $index): array
    {
        return PdfText::sheets((string) Storage::disk('tmp')->get($this->chunkPath($exportId, $index)));
    }

    public function test_the_job_configuration_matches_the_queue_precedent(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();
        $export = $this->createExport($project, [$this->createPage($project, 'Alpha', 'Corps.')->id]);

        $job = new RenderKnowledgeExportSection($export->id, 0);

        $this->assertSame(5, $job->tries);
        $this->assertSame([10, 30, 60, 300], $job->backoff);
        $this->assertSame($export->id, $job->exportId);
        $this->assertSame(0, $job->index);
    }

    public function test_renders_one_chunk_per_section_with_exact_metrics(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();
        Storage::fake('tmp');
        Queue::fake();

        $pages = [
            $this->createPage($project, 'Alpha', 'Contenu de la première section.'),
            $this->createPage($project, 'Beta', 'Contenu de la deuxième section.'),
            $this->createPage($project, 'Gamma', 'Contenu de la troisième section.'),
        ];
        $export = $this->createExport($project, array_map(fn (KnowledgePage $page) => $page->id, $pages));

        foreach ([0, 1, 2] as $index) {
            $this->runSection($export, $index);
        }

        // Every chunk is on the tmp disk at its expected path, readable,
        // with the page title on its first sheet — no leading blank sheet,
        // no running header nor footer label (the merge stamps numbering).
        foreach ($pages as $index => $page) {
            $this->assertTrue(Storage::disk('tmp')->exists($this->chunkPath($export->id, $index)));

            $sheets = $this->chunkSheets($export->id, $index);
            $this->assertGreaterThanOrEqual(1, count($sheets));
            $this->assertStringContainsString($page->title, $sheets[0]);
            $this->assertDoesNotMatchRegularExpression(
                '~'.preg_quote(__('knowledge_export.page'), '~').' \d+~',
                $sheets[0],
            );
            $this->assertStringNotContainsString(__('knowledge_export.document'), $sheets[0]);
        }

        $fresh = KnowledgeExport::query()->findOrFail($export->id);

        $this->assertSame(KnowledgeExportStatus::Rendering, $fresh->status);
        $this->assertSame(3, $fresh->sections_done);
        $this->assertSame([0, 1, 2], array_column($fresh->sections, 'index'));
        $this->assertSame($pages[0]->id, $fresh->sections[0]['pageId']);
        $this->assertGreaterThanOrEqual(1, $fresh->sections[0]['pageCount']);
        $this->assertSame(['page-'.$pages[0]->id => 1], $fresh->sections[0]['anchors']);

        // The glue is dispatched exactly once, for this export.
        Queue::assertPushed(GlueKnowledgeExport::class, 1);
        Queue::assertPushed(GlueKnowledgeExport::class, fn (GlueKnowledgeExport $job) => $job->exportId === $export->id);
    }

    public function test_replaying_a_rendered_section_is_a_no_op(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();
        Storage::fake('tmp');
        Queue::fake();

        $page = $this->createPage($project, 'Alpha', 'Contenu.');
        $export = $this->createExport($project, [$page->id]);

        $this->runSection($export, 0);
        // A retry replays the very same job: nothing must be counted twice.
        $this->runSection($export, 0);

        $fresh = KnowledgeExport::query()->findOrFail($export->id);

        $this->assertSame(1, $fresh->sections_done);
        $this->assertCount(1, $fresh->sections);
        $this->assertTrue(Storage::disk('tmp')->exists($this->chunkPath($export->id, 0)));

        Queue::assertPushed(GlueKnowledgeExport::class, 1);
    }

    public function test_a_missing_page_fails_the_rendering_with_a_clear_message(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();
        Storage::fake('tmp');

        $export = $this->createExport($project, ['01HB000NEVEREXISTED000000000']);
        $job = new RenderKnowledgeExportSection($export->id, 0);

        try {
            $job->handle(new PdfRenderer);
            $this->fail('The rendering should have stopped on the missing page.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('01HB000NEVEREXISTED000000000', $exception->getMessage());
            $this->assertStringContainsString('section 0', $exception->getMessage());
        }

        // The status flipped to rendering before the failure; the error is
        // only written by the final failure hook.
        $fresh = KnowledgeExport::query()->findOrFail($export->id);

        $this->assertSame(KnowledgeExportStatus::Rendering, $fresh->status);
        $this->assertNull($fresh->error);
        $this->assertFalse(Storage::disk('tmp')->exists($this->chunkPath($export->id, 0)));
    }

    public function test_a_page_trashed_since_the_request_fails_the_rendering(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();
        Storage::fake('tmp');

        $page = $this->createPage($project, 'Corbeille', 'Partie au rebut.');
        $export = $this->createExport($project, [$page->id]);
        $page->delete();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($page->id);

        $this->runSection($export, 0);
    }

    public function test_the_final_failure_marks_the_export_failed(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();
        $export = $this->createExport($project, [$this->createPage($project, 'Alpha', 'Corps.')->id]);

        (new RenderKnowledgeExportSection($export->id, 2))->failed(new \RuntimeException('Le moteur de rendu a échoué.'));

        $fresh = KnowledgeExport::query()->findOrFail($export->id);

        $this->assertSame(KnowledgeExportStatus::Failed, $fresh->status);
        $this->assertSame('Section 3 : Le moteur de rendu a échoué.', $fresh->error);
    }

    public function test_the_error_message_is_truncated_to_a_reasonable_size(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();
        $export = $this->createExport($project, [$this->createPage($project, 'Alpha', 'Corps.')->id]);

        (new RenderKnowledgeExportSection($export->id, 0))->failed(new \RuntimeException(str_repeat('a', 1000)));

        $error = KnowledgeExport::query()->findOrFail($export->id)->error;

        $this->assertIsString($error);
        $this->assertStringStartsWith('Section 1 : ', $error);
        $this->assertLessThanOrEqual(510, mb_strlen($error));
    }

    public function test_failure_accounting_ignores_terminal_or_missing_exports(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();

        // A deleted export: the failure hook is a silent no-op.
        (new RenderKnowledgeExportSection('01HB000NOEXPORT0000000000000', 0))->failed(new \RuntimeException('trop tard'));

        // An export already failed keeps its first error message.
        $failed = KnowledgeExport::factory()->failed('Premier problème')->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
        ]);
        (new RenderKnowledgeExportSection($failed->id, 1))->failed(new \RuntimeException('second problème'));

        // An export already ready is never marked failed.
        $ready = KnowledgeExport::factory()->state(['page_ids' => ['01HB0PAGE1']])->ready()->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
        ]);
        (new RenderKnowledgeExportSection($ready->id, 0))->failed(new \RuntimeException('hors délai'));

        $this->assertSame('Premier problème', $failed->refresh()->error);
        $this->assertSame(KnowledgeExportStatus::Ready, $ready->refresh()->status);
        $this->assertNull($ready->error);
    }

    public function test_a_failed_export_stops_the_job_before_rendering(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();
        Storage::fake('tmp');
        Queue::fake();

        // The page id does not exist: if the job did not stop early, it
        // would throw on the missing page.
        $export = KnowledgeExport::factory()->failed('Déjà en échec')->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
            'page_ids' => ['01HB000NEVEREXISTED000000000000'],
            'sections_total' => 1,
        ]);

        $this->runSection($export, 0);

        $this->assertFalse(Storage::disk('tmp')->exists($this->chunkPath($export->id, 0)));
        Queue::assertNothingPushed();
    }

    public function test_a_section_of_a_deleted_export_is_a_no_op(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();
        Storage::fake('tmp');
        Queue::fake();

        $page = $this->createPage($project, 'Alpha', 'Contenu.');
        $export = $this->createExport($project, [$page->id]);
        KnowledgeExport::withoutWorkspaceScope()->whereKey($export->id)->delete();

        $this->runSection($export, 0);

        $this->assertFalse(Storage::disk('tmp')->exists($this->chunkPath($export->id, 0)));
        Queue::assertNothingPushed();
    }

    public function test_out_of_order_sections_stay_consistent_and_glue_once(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();
        Storage::fake('tmp');
        Queue::fake();

        $pages = [
            $this->createPage($project, 'Alpha', 'Un.'),
            $this->createPage($project, 'Beta', 'Deux.'),
            $this->createPage($project, 'Gamma', 'Trois.'),
        ];
        $export = $this->createExport($project, array_map(fn (KnowledgePage $page) => $page->id, $pages));

        // The workers finish in whatever order the queue gives them.
        $this->runSection($export, 1);
        $this->runSection($export, 2);
        $this->runSection($export, 0);

        $fresh = KnowledgeExport::query()->findOrFail($export->id);

        $this->assertSame(3, $fresh->sections_done);
        $this->assertSame([0, 1, 2], array_column($fresh->sections, 'index'));
        $this->assertSame($pages[2]->id, $fresh->sections[2]['pageId']);

        Queue::assertPushed(GlueKnowledgeExport::class, 1);
    }

    public function test_a_glossary_page_renders_the_glossary_variant(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();
        Storage::fake('tmp');
        Queue::fake();

        $page = $this->createPage($project, 'Glossaire du projet', 'Terme : définition.');
        $export = $this->createExport($project, [$page->id]);

        $this->runSection($export, 0);

        $sheets = $this->chunkSheets($export->id, 0);

        // The glossary kicker sits above the breadcrumb, like the
        // synchronous document prints it — uppercased by text-transform,
        // the glyphs the engine draws carry the uppercase form (same
        // expectation as the synchronous export test).
        $this->assertStringContainsString(mb_strtoupper(__('knowledge_export.glossary')), $sheets[0]);
        $this->assertStringContainsString('Site vitrine', $sheets[0]);
    }

    public function test_the_breadcrumb_carries_the_project_and_the_living_ancestors(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();
        Storage::fake('tmp');
        Queue::fake();

        $root = $this->createPage($project, 'Racine', 'La racine.');
        $child = $this->createPage($project, 'Feuille', 'La feuille.', $root->id);
        $export = $this->createExport($project, [$child->id]);

        $this->runSection($export, 0);

        $sheets = $this->chunkSheets($export->id, 0);

        $this->assertStringContainsString('Site vitrine › Racine', $sheets[0]);
        $this->assertStringContainsString('Feuille', $sheets[0]);
    }

    public function test_a_page_whose_ancestor_was_trashed_reads_at_the_root(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();
        Storage::fake('tmp');
        Queue::fake();

        $root = $this->createPage($project, 'Racine', 'La racine.');
        $child = $this->createPage($project, 'Feuille', 'La feuille.', $root->id);
        $export = $this->createExport($project, [$child->id]);
        $root->delete();

        // The trashed ancestor must not break the rendering: the section
        // is read at the root level, like the synchronous export does.
        $this->runSection($export, 0);

        $sheets = $this->chunkSheets($export->id, 0);

        $this->assertStringContainsString('Site vitrine', $sheets[0]);
        $this->assertStringNotContainsString('Racine', $sheets[0]);
    }
}
