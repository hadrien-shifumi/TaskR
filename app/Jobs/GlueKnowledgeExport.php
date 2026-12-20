<?php

namespace App\Jobs;

use App\Enums\KnowledgeExportStatus;
use App\Models\KnowledgeExport;
use App\Models\KnowledgePage;
use App\Models\Project;
use App\Models\Workspace;
use App\Support\KnowledgeExportMerger;
use App\Support\KnowledgeExportPages;
use App\Support\PdfRenderer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToWriteFile;
use RuntimeException;
use Throwable;

/**
 * Merges the rendered section chunks of a knowledge export into the
 * final PDF and stores it on the private disk.
 *
 * Dispatched exactly once, by the rendering job that recorded the last
 * section of the snapshot. The snapshot is checked first — every section
 * rendered, every chunk on the disk — then the cover, the glossary chunk
 * and the summary open the document, the sections follow in the order of
 * the snapshot, and every sheet is stamped with the running header and
 * the global numbering. The file lands under its workspace on the private
 * disk, the export settles ready with its sheet count, size and path,
 * and the scratch directory is wiped.
 *
 * The export settles ready only from the rendering state: a failure that
 * landed meanwhile wins, and the file just written is removed rather
 * than left behind. A definitive failure marks the export failed, keeping
 * the first error, and cleans both disks.
 */
class GlueKnowledgeExport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    /** @var array<int, int> */
    public array $backoff = [10, 30, 60, 300];

    public function __construct(public string $exportId) {}

    public function handle(PdfRenderer $renderer): void
    {
        $export = KnowledgeExport::withoutWorkspaceScope()->whereKey($this->exportId)->first();

        if ($export === null || $this->isSettled($export)) {
            return;
        }

        $sections = $this->measures($export);

        // The workspace scope is bound to the HTTP request, not to a
        // worker: the project is read free of it.
        $merged = (new KnowledgeExportMerger($renderer))->merge(
            Workspace::findOrFail($export->workspace_id)->name,
            Project::withoutWorkspaceScope()->findOrFail($export->project_id)->name,
            $this->pages($export),
            $sections,
            fn (int $index): string => (string) Storage::disk('tmp')->get($this->chunkPath($index)),
        );

        $path = $this->store($export, $merged['pdf']);

        $settled = KnowledgeExport::withoutWorkspaceScope()
            ->whereKey($this->exportId)
            ->where('status', KnowledgeExportStatus::Rendering->value)
            ->update([
                'status' => KnowledgeExportStatus::Ready->value,
                'error' => null,
                'page_count' => $merged['sheets'],
                'file_size' => strlen($merged['pdf']),
                'file_path' => $path,
            ]);

        if (! $settled) {
            // The export left the rendering state meanwhile: its file
            // would be an orphan on the private disk.
            Storage::disk('local')->delete($path);
        }

        Storage::disk('tmp')->deleteDirectory($this->directory());
    }

    /**
     * The attempts are exhausted: the export carries the failure for its
     * requester, and leaves nothing behind on either disk. The first
     * failure wins, a settled export is never touched.
     */
    public function failed(Throwable $exception): void
    {
        $export = KnowledgeExport::withoutWorkspaceScope()->whereKey($this->exportId)->first();

        if ($export !== null && $this->isSettled($export)) {
            return;
        }

        Storage::disk('tmp')->deleteDirectory($this->directory());

        if ($export === null) {
            return;
        }

        Storage::disk('local')->delete($this->filePath($export));

        KnowledgeExport::withoutWorkspaceScope()
            ->whereKey($this->exportId)
            ->where('status', '!=', KnowledgeExportStatus::Failed->value)
            ->update([
                'status' => KnowledgeExportStatus::Failed->value,
                'error' => Str::limit('Assemblage : '.$exception->getMessage(), 500),
            ]);
    }

    /**
     * Whether the export reached a terminal state: there is nothing left
     * to assemble — the error is kept, the file is stored.
     */
    private function isSettled(KnowledgeExport $export): bool
    {
        return in_array($export->status, [KnowledgeExportStatus::Failed, KnowledgeExportStatus::Ready], true);
    }

    /**
     * Write the assembled file on the private disk, under its workspace.
     * The disk fails silently by configuration, a disk set to throw
     * answers otherwise: both end as the same readable refusal — its
     * answer is the only signal that the file is not there.
     */
    private function store(KnowledgeExport $export, string $pdf): string
    {
        $path = $this->filePath($export);
        $message = "Impossible d'écrire le fichier de l'export {$this->exportId} sur le disque privé.";

        try {
            $written = Storage::disk('local')->put($path, $pdf);
        } catch (UnableToWriteFile|UnableToCreateDirectory $exception) {
            throw new RuntimeException($message, 0, $exception);
        }

        if (! $written) {
            throw new RuntimeException($message);
        }

        return $path;
    }

    /**
     * The measures of a complete snapshot, in its order, every chunk on
     * the disk: the merge trusts these numbers to paginate the document,
     * a section missing or crossed would deliver a shorter or misnumbered
     * file.
     *
     * @return list<array{index: int, pageId: string, pageCount: int}>
     */
    private function measures(KnowledgeExport $export): array
    {
        $pageIds = $export->page_ids ?? [];
        $total = $export->sections_total;

        if ($total < 1) {
            throw new RuntimeException("L'export {$this->exportId} ne comporte aucune section à assembler.");
        }

        if (count($pageIds) !== $total) {
            throw new RuntimeException("Le cliché de l'export {$this->exportId} liste ".count($pageIds)." pages pour {$total} sections.");
        }

        $sections = collect($export->sections ?? [])->sortBy('index')->values();

        if ($export->sections_done !== $total || count($sections) !== $total) {
            throw new RuntimeException("Cliché incomplet pour l'export {$this->exportId} : {$export->sections_done} sur {$total} sections rendues.");
        }

        $measures = [];

        foreach ($pageIds as $index => $pageId) {
            $section = $sections->get($index);
            $pageCount = $section['pageCount'] ?? null;

            if (($section['index'] ?? null) !== $index || ($section['pageId'] ?? null) !== $pageId || ! is_int($pageCount) || $pageCount < 1) {
                throw new RuntimeException("La section {$index} de l'export {$this->exportId} ne correspond pas à la page {$pageId} du cliché.");
            }

            if (! Storage::disk('tmp')->exists($this->chunkPath($index))) {
                throw new RuntimeException("Fichier de la section {$index} introuvable pour l'export {$this->exportId}.");
            }

            $measures[] = ['index' => $index, 'pageId' => $pageId, 'pageCount' => $pageCount];
        }

        return $measures;
    }

    /**
     * The pages of the snapshot, in its order, as the summary reads them:
     * their title and the pages above them. The snapshot is frozen: a
     * page trashed since it was rendered keeps its place, under the title
     * it was rendered with.
     *
     * @return array<int, array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}>
     */
    private function pages(KnowledgeExport $export): array
    {
        $pages = KnowledgePage::withoutWorkspaceScope()->withTrashed()->findMany($export->page_ids ?? [])->keyBy('id');

        return array_map(function (string $pageId) use ($pages): array {
            $page = $pages->get($pageId);

            if ($page === null) {
                throw new RuntimeException("Page {$pageId} introuvable pour l'export {$this->exportId}.");
            }

            return KnowledgeExportPages::ofPage($page);
        }, $export->page_ids ?? []);
    }

    private function directory(): string
    {
        return "knowledge-exports/{$this->exportId}";
    }

    private function chunkPath(int $index): string
    {
        return $this->directory()."/{$index}.pdf";
    }

    /**
     * The file of the export on the private disk: one directory per
     * workspace, the export's identifier as the file name.
     */
    private function filePath(KnowledgeExport $export): string
    {
        return 'knowledge-exports/'.$export->workspace_id.'/'.$export->id.'.pdf';
    }
}
