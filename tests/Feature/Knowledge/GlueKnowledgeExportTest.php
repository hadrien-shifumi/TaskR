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
use App\Support\KnowledgeExportDocument;
use App\Support\KnowledgeExportPages;
use App\Support\PdfRenderer;
use App\Support\PdfRendering;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Support\AssembledPdf;
use Tests\Support\PdfText;
use Tests\TestCase;

/**
 * The queued assembly of a knowledge export: every rendered section is
 * checked, merged with its preface into one file stamped with the global
 * numbering, stored on the private disk, and the export settles ready
 * with its sheet count, size and path — the scratch directory wiped. A
 * missing chunk, an unwritable disk or any failure settles it failed with
 * a readable message and leaves nothing behind.
 */
class GlueKnowledgeExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('tmp');
        Storage::fake('local');
        $this->app->setLocale('fr');
        $this->travelTo(new CarbonImmutable('2026-12-17 09:00:00', 'UTC'));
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

    private function createPage(Project $project, string $title, string $body): KnowledgePage
    {
        return KnowledgePage::factory()->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
            'title' => $title,
            'body' => $body,
        ]);
    }

    /**
     * An export of the given pages, not rendered yet.
     *
     * @param  array<string, string>  $pages  Page titles and bodies, in the snapshot order.
     * @return array{0: KnowledgeExport, 1: list<KnowledgePage>}
     */
    private function pendingExport(Project $project, array $pages): array
    {
        $created = [];

        foreach ($pages as $title => $body) {
            $created[] = $this->createPage($project, $title, $body);
        }

        $export = KnowledgeExport::factory()->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
            'page_ids' => array_map(fn (KnowledgePage $page): string => $page->id, $created),
            'sections_total' => count($created),
        ]);

        return [$export, $created];
    }

    /**
     * An export whose sections were all rendered: the chunks are on the
     * tmp disk, the merge job is queued and did not run.
     *
     * @param  array<string, string>  $pages
     * @return array{0: KnowledgeExport, 1: list<KnowledgePage>}
     */
    private function renderedExport(Project $project, array $pages): array
    {
        [$export, $created] = $this->pendingExport($project, $pages);

        Queue::fake();

        // The workers finish in whatever order the queue gives them.
        foreach (array_reverse(array_keys($created)) as $index) {
            $this->render($export, $index);
        }

        Queue::assertPushed(GlueKnowledgeExport::class, 1);

        return [$export->fresh(), $created];
    }

    private function render(KnowledgeExport $export, int $index): void
    {
        (new RenderKnowledgeExportSection($export->id, $index))->handle(new PdfRenderer);
    }

    private function glue(KnowledgeExport $export, ?PdfRenderer $renderer = null): void
    {
        (new GlueKnowledgeExport($export->id))->handle($renderer ?? new PdfRenderer);
    }

    private function scratchDirectory(KnowledgeExport $export): string
    {
        return "knowledge-exports/{$export->id}";
    }

    private function filePath(KnowledgeExport $export): string
    {
        return "knowledge-exports/{$export->workspace_id}/{$export->id}.pdf";
    }

    /**
     * @return list<string>
     */
    private function storedSheets(KnowledgeExport $export): array
    {
        return PdfText::sheets(AssembledPdf::flattened($this->storedPdf($export)));
    }

    private function storedPdf(KnowledgeExport $export): string
    {
        $pdf = Storage::disk('local')->get($this->filePath($export));

        $this->assertNotNull($pdf, 'The assembled file must be stored on the private disk.');

        return $pdf;
    }

    /**
     * The lines of every sheet, sorted: what each sheet carries, whatever
     * the order it was drawn in.
     *
     * @param  list<string>  $sheets
     * @return list<list<string>>
     */
    private function sortedLines(array $sheets): array
    {
        return array_map(function (string $sheet): array {
            $lines = explode("\n", $sheet);
            sort($lines, SORT_STRING);

            return $lines;
        }, $sheets);
    }

    // ── Configuration and early exits ───────────────────────────────────

    public function test_the_job_configuration_matches_the_queue_precedent(): void
    {
        [, , $project] = $this->setupProject();
        [$export] = $this->pendingExport($project, ['Alpha' => 'Corps.']);

        $job = new GlueKnowledgeExport($export->id);

        $this->assertSame(5, $job->tries);
        $this->assertSame([10, 30, 60, 300], $job->backoff);
        $this->assertSame($export->id, $job->exportId);
    }

    public function test_an_absent_or_settled_export_is_a_no_op(): void
    {
        [, , $project] = $this->setupProject();

        // A deleted export: nothing to assemble, nothing written.
        (new GlueKnowledgeExport('01HB000NOEXPORT0000000000000'))->handle(new PdfRenderer);
        $this->assertSame([], Storage::disk('local')->allFiles());

        // An export already failed keeps its error and its chunks.
        $failed = KnowledgeExport::factory()->failed('Déjà en échec')->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
            'page_ids' => ['01HB000NEVEREXISTED000000000000'],
            'sections_total' => 1,
        ]);
        Storage::disk('tmp')->put($this->scratchDirectory($failed).'/0.pdf', '%PDF-chunk');

        $this->glue($failed);

        $this->assertSame('Déjà en échec', $failed->fresh()->error);
        $this->assertTrue(Storage::disk('tmp')->exists($this->scratchDirectory($failed).'/0.pdf'));

        // An export already ready keeps its file: it is not assembled twice.
        $ready = KnowledgeExport::factory()->ready()->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
        ]);
        Storage::disk('local')->put($this->filePath($ready), '%PDF-ancien');

        $this->glue($ready);

        $this->assertSame('%PDF-ancien', Storage::disk('local')->get($this->filePath($ready)));
        $this->assertSame(KnowledgeExportStatus::Ready, $ready->fresh()->status);
        $this->assertSame([$this->filePath($ready)], Storage::disk('local')->allFiles());
    }

    public function test_an_incomplete_snapshot_fails_before_merging(): void
    {
        [, , $project] = $this->setupProject();
        [$export] = $this->pendingExport($project, ['Alpha' => 'Un.', 'Bêta' => 'Deux.', 'Gamma' => 'Trois.']);

        Queue::fake();
        $this->render($export, 0);
        $this->render($export, 2);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('2 sur 3 sections rendues');

        $this->glue($export);
    }

    public function test_a_section_recorded_for_another_page_fails_before_merging(): void
    {
        [, , $project] = $this->setupProject();
        [$export] = $this->renderedExport($project, ['Alpha' => 'Un.', 'Bêta' => 'Deux.']);

        // The measures got crossed: section 1 claims the page of section 0.
        $sections = $export->sections ?? [];
        $sections[1]['pageId'] = $sections[0]['pageId'];
        $export->sections = $sections;
        $export->save();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('La section 1');

        $this->glue($export);
    }

    // ── Failures ─────────────────────────────────────────────────────────

    public function test_a_missing_chunk_file_fails_with_a_clear_message_and_leaves_nothing_behind(): void
    {
        [, , $project] = $this->setupProject();
        [$export] = $this->renderedExport($project, ['Alpha' => 'Un.', 'Bêta' => 'Deux.']);

        Storage::disk('tmp')->delete($this->scratchDirectory($export).'/1.pdf');

        $job = new GlueKnowledgeExport($export->id);

        try {
            $job->handle(new PdfRenderer);
            $this->fail('The assembly should have stopped on the missing chunk.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('section 1', $exception->getMessage());
            $this->assertStringContainsString('introuvable', $exception->getMessage());
        }

        // The attempts are exhausted: the export carries the failure, the
        // scratch directory is gone, no file was stored.
        $job->failed(new RuntimeException('Fichier de la section 1 introuvable.'));

        $fresh = $export->fresh();

        $this->assertSame(KnowledgeExportStatus::Failed, $fresh->status);
        $this->assertSame('Assemblage : Fichier de la section 1 introuvable.', $fresh->error);
        $this->assertFalse(Storage::disk('tmp')->exists($this->scratchDirectory($export)));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_the_final_failure_marks_the_export_failed_and_cleans_both_disks(): void
    {
        [, , $project] = $this->setupProject();
        [$export] = $this->renderedExport($project, ['Alpha' => 'Un.']);

        Storage::disk('local')->put($this->filePath($export), '%PDF-partiel');

        $this->assertTrue(Storage::disk('tmp')->exists($this->scratchDirectory($export).'/0.pdf'));

        (new GlueKnowledgeExport($export->id))->failed(new RuntimeException('Le moteur de fusion a échoué.'));

        $fresh = $export->fresh();

        $this->assertSame(KnowledgeExportStatus::Failed, $fresh->status);
        $this->assertSame('Assemblage : Le moteur de fusion a échoué.', $fresh->error);
        $this->assertNull($fresh->file_path);
        $this->assertFalse(Storage::disk('tmp')->exists($this->scratchDirectory($export)));
        $this->assertFalse(Storage::disk('local')->exists($this->filePath($export)));
    }

    public function test_failure_accounting_keeps_the_first_error_and_never_touches_a_ready_export(): void
    {
        [, , $project] = $this->setupProject();

        $failed = KnowledgeExport::factory()->failed('Premier problème')->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
        ]);
        (new GlueKnowledgeExport($failed->id))->failed(new RuntimeException('second problème'));

        // An export already ready keeps its file: it is delivered.
        $ready = KnowledgeExport::factory()->ready()->create([
            'workspace_id' => $project->workspace_id,
            'project_id' => $project->id,
        ]);
        Storage::disk('local')->put($this->filePath($ready), '%PDF-livré');

        (new GlueKnowledgeExport($ready->id))->failed(new RuntimeException('hors délai'));

        $this->assertSame('Premier problème', $failed->fresh()->error);
        $this->assertSame(KnowledgeExportStatus::Ready, $ready->fresh()->status);
        $this->assertNull($ready->fresh()->error);
        $this->assertSame('%PDF-livré', Storage::disk('local')->get($this->filePath($ready)));
    }

    public function test_the_failure_of_a_deleted_export_cleans_its_scratch_directory(): void
    {
        [, , $project] = $this->setupProject();
        [$export] = $this->renderedExport($project, ['Alpha' => 'Un.']);

        KnowledgeExport::withoutWorkspaceScope()->whereKey($export->id)->delete();

        $this->assertTrue(Storage::disk('tmp')->exists($this->scratchDirectory($export)));

        (new GlueKnowledgeExport($export->id))->failed(new RuntimeException('trop tard'));

        $this->assertFalse(Storage::disk('tmp')->exists($this->scratchDirectory($export)));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_the_error_message_is_truncated_to_a_reasonable_size(): void
    {
        [, , $project] = $this->setupProject();
        [$export] = $this->pendingExport($project, ['Alpha' => 'Corps.']);

        (new GlueKnowledgeExport($export->id))->failed(new RuntimeException(str_repeat('a', 1000)));

        $error = $export->fresh()->error;

        $this->assertIsString($error);
        $this->assertStringStartsWith('Assemblage : ', $error);
        $this->assertLessThanOrEqual(510, mb_strlen($error));
    }

    public function test_a_page_gone_from_the_database_fails_the_assembly(): void
    {
        [, , $project] = $this->setupProject();
        [$export, $pages] = $this->renderedExport($project, ['Alpha' => 'Un.']);

        KnowledgePage::withoutWorkspaceScope()->withTrashed()->whereKey($pages[0]->id)->forceDelete();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($pages[0]->id);

        $this->glue($export);
    }

    public function test_an_unwritable_private_disk_fails_the_export_and_leaves_nothing_behind(): void
    {
        [, , $project] = $this->setupProject();
        [$export] = $this->renderedExport($project, ['Alpha' => 'Un.']);

        // A file sits where the workspace directory should be created.
        Storage::disk('local')->put('knowledge-exports/'.$export->workspace_id, 'bloqué');

        $job = new GlueKnowledgeExport($export->id);

        try {
            $job->handle(new PdfRenderer);
            $this->fail('The assembly should have stopped on the unwritable disk.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('disque privé', $exception->getMessage());
        }

        $job->failed(new RuntimeException('Impossible d\'écrire le fichier.'));

        $fresh = $export->fresh();

        $this->assertSame(KnowledgeExportStatus::Failed, $fresh->status);
        $this->assertSame('Assemblage : Impossible d\'écrire le fichier.', $fresh->error);
        $this->assertNull($fresh->file_path);
        $this->assertFalse(Storage::disk('tmp')->exists($this->scratchDirectory($export)));
        $this->assertSame(['knowledge-exports/'.$export->workspace_id], Storage::disk('local')->allFiles());
    }

    public function test_an_export_failed_meanwhile_keeps_its_error_and_stores_no_file(): void
    {
        [, , $project] = $this->setupProject();
        [$export] = $this->renderedExport($project, ['Alpha' => 'Un.']);

        // A failure lands while the document is being assembled.
        $renderer = new class($export->id) extends PdfRenderer
        {
            public function __construct(private readonly string $flippingExportId) {}

            public function render(string $html, string $anchorPrefix = ''): PdfRendering
            {
                KnowledgeExport::withoutWorkspaceScope()
                    ->whereKey($this->flippingExportId)
                    ->update(['status' => KnowledgeExportStatus::Failed->value, 'error' => 'Premier échec']);

                return parent::render($html, $anchorPrefix);
            }
        };

        $this->glue($export, $renderer);

        $fresh = $export->fresh();

        $this->assertSame(KnowledgeExportStatus::Failed, $fresh->status);
        $this->assertSame('Premier échec', $fresh->error);
        $this->assertNull($fresh->file_path);
        $this->assertFalse(Storage::disk('local')->exists($this->filePath($export)));
        $this->assertFalse(Storage::disk('tmp')->exists($this->scratchDirectory($export)));
    }

    // ── The assembled document ───────────────────────────────────────────

    public function test_a_full_export_is_assembled_stored_and_marked_ready(): void
    {
        [, , $project] = $this->setupProject();
        [$export] = $this->pendingExport($project, [
            'Alpha' => 'Le corps alpha.',
            'Glossaire du projet' => 'Terme : définition.',
            'Bêta' => 'Le corps bêta.',
        ]);

        // The real queue, synchronous: the section jobs run, the last one
        // hands over to the merge job.
        foreach ([2, 0, 1] as $index) {
            RenderKnowledgeExportSection::dispatch($export->id, $index);
        }

        $fresh = $export->fresh();

        $this->assertSame(KnowledgeExportStatus::Ready, $fresh->status);
        $this->assertNull($fresh->error);
        $this->assertSame($this->filePath($export), $fresh->file_path);
        $this->assertSame([0, 1, 2], array_column($fresh->sections ?? [], 'index'));

        $pdf = $this->storedPdf($export);

        $this->assertSame('%PDF', substr($pdf, 0, 4));
        $this->assertSame(strlen($pdf), $fresh->file_size);
        $this->assertSame(PdfText::sheetCount($pdf), $fresh->page_count);
        $this->assertSame(5, $fresh->page_count);

        // The scratch directory is gone.
        $this->assertFalse(Storage::disk('tmp')->exists($this->scratchDirectory($export)));

        $sheets = $this->storedSheets($export);

        // Cover: project, workspace, page count, assembly date.
        $this->assertStringContainsString('Site vitrine', $sheets[0]);
        $this->assertStringContainsString('WS', $sheets[0]);
        $this->assertStringContainsString('3 pages de connaissance exportées', $sheets[0]);
        $this->assertStringContainsString('17 décembre 2026', $sheets[0]);

        // The glossary opens the document, with its kicker.
        $this->assertStringContainsString(mb_strtoupper(__('knowledge_export.glossary')), $sheets[1]);
        $this->assertStringContainsString('Terme : définition.', $sheets[1]);

        // The summary, numbered with the global sheets.
        $lines = explode("\n", $sheets[2]);
        $this->assertContains('Sommaire', $lines);
        $this->assertContains('Glossaire du projet 2', $lines);
        $this->assertContains('Alpha 4', $lines);
        $this->assertContains('Bêta 5', $lines);

        // The sections, each on its own sheet.
        $this->assertContains('Alpha', explode("\n", $sheets[3]));
        $this->assertContains('Bêta', explode("\n", $sheets[4]));

        // Every sheet carries the running header and its global number.
        foreach ($sheets as $index => $sheet) {
            $this->assertStringContainsString('Site vitrine — Base de connaissance', $sheet);
            $this->assertStringContainsString('Page '.($index + 1).' sur 5', $sheet);
        }
    }

    public function test_the_assembled_document_reads_like_the_synchronous_export(): void
    {
        [, $workspace, $project] = $this->setupProject();
        [$export] = $this->pendingExport($project, [
            'Feuille' => str_repeat("Un paragraphe de plusieurs mots pour remplir la feuille.\n\n", 80),
            'Lexique métier' => 'MARKER-LEXIQUE : le vocabulaire du métier.',
            'Racine' => "## Sous-titre\n\nLe corps de la racine.",
        ]);

        $synchronous = $this->app->make(KnowledgeExportDocument::class)->pdf(
            $workspace->name,
            $project->name,
            KnowledgeExportPages::of($project),
        );

        foreach ([2, 1, 0] as $index) {
            RenderKnowledgeExportSection::dispatch($export->id, $index);
        }

        $this->assertSame(
            $this->sortedLines(PdfText::sheets($synchronous)),
            $this->sortedLines($this->storedSheets($export)),
            'Every sheet of the assembled export carries the lines of the export rendered in one piece.',
        );
    }
}
