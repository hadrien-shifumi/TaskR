<?php

namespace App\Jobs;

use App\Enums\KnowledgeExportStatus;
use App\Models\KnowledgeExport;
use App\Models\KnowledgePage;
use App\Models\Project;
use App\Support\KnowledgeExportDocument;
use App\Support\KnowledgeExportPages;
use App\Support\PdfRenderer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Renders one section of a knowledge export as a standalone PDF chunk.
 *
 * One job per page of the snapshot taken at request time: a worker's
 * memory stays bounded whatever the size of the project. The chunk lands
 * on the tmp disk and its metrics (sheet count, per-page anchors) are
 * recorded on the export row under a row lock — several jobs can finish
 * at once, no write is lost and no section is counted twice, so replaying
 * a delivered job is a no-op. The one job whose recording completes the
 * snapshot dispatches the merge, after the transaction.
 *
 * A page gone since the request (trashed) fails the job: the snapshot is
 * frozen, the export fails rather than delivering a shorter document. A
 * definitive failure marks the export failed, keeping the first error.
 */
class RenderKnowledgeExportSection implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    /** @var array<int, int> */
    public array $backoff = [10, 30, 60, 300];

    public function __construct(
        public string $exportId,
        public int $index,
    ) {}

    public function handle(PdfRenderer $renderer): void
    {
        $export = KnowledgeExport::withoutWorkspaceScope()->whereKey($this->exportId)->first();

        if ($export === null || $this->isSettled($export)) {
            return;
        }

        // The first job to arrive flips the status, atomically and only
        // from the pending state: a blind save would race the request.
        KnowledgeExport::withoutWorkspaceScope()
            ->whereKey($this->exportId)
            ->where('status', KnowledgeExportStatus::Pending)
            ->update(['status' => KnowledgeExportStatus::Rendering->value]);

        $pageId = $export->page_ids[$this->index] ?? null;

        if ($pageId === null) {
            throw new RuntimeException("Section {$this->index} absente du cliché de l'export {$this->exportId}.");
        }

        // The workspace scope is bound to the HTTP request, not to a
        // worker: the snapshot's page is read free of it. The soft-delete
        // scope still applies — a trashed page is gone.
        $page = KnowledgePage::withoutWorkspaceScope()->find($pageId);

        if ($page === null) {
            throw new RuntimeException("Page {$pageId} introuvable pour la section {$this->index}.");
        }

        $rendering = $renderer->render($this->html($export, $page), KnowledgeExportDocument::ANCHOR_PREFIX);

        Storage::disk('tmp')->put($this->chunkPath(), $rendering->pdf);

        if ($this->record($pageId, $rendering->pageCount, $rendering->anchorPages)) {
            GlueKnowledgeExport::dispatch($this->exportId);
        }
    }

    /**
     * The attempts are exhausted: the export carries the failure for its
     * requester. The first failure wins, a settled export is never
     * touched.
     */
    public function failed(Throwable $exception): void
    {
        $export = KnowledgeExport::withoutWorkspaceScope()->whereKey($this->exportId)->first();

        if ($export === null || $this->isSettled($export)) {
            return;
        }

        KnowledgeExport::withoutWorkspaceScope()
            ->whereKey($this->exportId)
            ->where('status', '!=', KnowledgeExportStatus::Failed->value)
            ->update([
                'status' => KnowledgeExportStatus::Failed->value,
                'error' => Str::limit('Section '.($this->index + 1).' : '.$exception->getMessage(), 500),
            ]);
    }

    /**
     * Whether the export reached a terminal state: the section jobs have
     * nothing left to do — the error is kept, the file is stored.
     */
    private function isSettled(KnowledgeExport $export): bool
    {
        return in_array($export->status, [KnowledgeExportStatus::Failed, KnowledgeExportStatus::Ready], true);
    }

    private function chunkPath(): string
    {
        return "knowledge-exports/{$this->exportId}/{$this->index}.pdf";
    }

    /**
     * The section as HTML: the exact rendering of the synchronous
     * document, sheet geometry included — the footer space is reserved,
     * the numbering itself is stamped later, on the merged file.
     */
    private function html(KnowledgeExport $export, KnowledgePage $page): string
    {
        $project = Project::withoutWorkspaceScope()->findOrFail($export->project_id);

        return view('pdf.knowledge-export-section', [
            'section' => KnowledgeExportDocument::section(KnowledgeExportPages::ofPage($page), $project->name),
            'isGlossary' => KnowledgeExportDocument::isGlossaryTitle($page->title),
            'glossaryLabel' => __('knowledge_export.glossary'),
        ])->render();
    }

    /**
     * Everything the accounting writes happens under the row lock, on a
     * fresh read: the merged metrics, the incremented counter, the glue
     * decision. A section already recorded (a replayed delivery) is a
     * no-op — exactly one job can observe the completed snapshot.
     *
     * Returns whether this recording completed the snapshot. The glue is
     * dispatched by the caller, after the transaction: a dispatch inside
     * would run with the row still locked.
     *
     * @param  array<string, int>  $anchorPages
     */
    private function record(string $pageId, int $pageCount, array $anchorPages): bool
    {
        return DB::transaction(function () use ($pageId, $pageCount, $anchorPages): bool {
            $export = KnowledgeExport::withoutWorkspaceScope()
                ->whereKey($this->exportId)
                ->lockForUpdate()
                ->first();

            if ($export === null || $this->isSettled($export)) {
                return false;
            }

            /** @var Collection<int, array<string, mixed>> $sections */
            $sections = collect($export->sections ?? []);

            if ($sections->contains('index', $this->index)) {
                return false;
            }

            $sections->push([
                'index' => $this->index,
                'pageId' => $pageId,
                'pageCount' => $pageCount,
                'anchors' => $anchorPages,
            ]);

            $export->sections = $sections->sortBy('index')->values()->all();
            $export->sections_done = $export->sections_done + 1;
            $export->save();

            return $export->sections_done === $export->sections_total;
        });
    }
}
