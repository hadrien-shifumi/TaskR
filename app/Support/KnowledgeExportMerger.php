<?php

namespace App\Support;

use Closure;
use RuntimeException;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;

/**
 * Assembles the final PDF of a knowledge export.
 *
 * The section chunks were rendered apart (one job each). The cover and the
 * summary are rendered here, and the whole is merged by the FPDI engine
 * in the reading order: cover, glossary chunk when a page names a
 * glossary, summary, then every other section of the snapshot.
 *
 * The running header and the global numbering « Page X sur Y » are
 * stamped by an overlay: a transparent document of exactly as many
 * sheets as the merged file, rendered by the same engine with the same
 * stylesheet — the same font, size and margins as the document rendered
 * in one piece, by construction — and laid over every sheet. The merge
 * engine itself writes no text.
 *
 * The summary is the only part whose length depends on the numbers it
 * prints: it is rendered until the numbers it prints are those computed
 * for its own sheet count (one rendering in practice, a second when the
 * summary overflows its sheet, a third one confirms). Should it never
 * settle, it is delivered without numbers — never wrong ones. The rest
 * of the document stays exact: its sheet counts are all measured.
 */
class KnowledgeExportMerger
{
    /** The numbered renderings of the summary at most; the last one, without numbers, ends the matter. */
    public const SUMMARY_ATTEMPTS = 3;

    public function __construct(private readonly PdfRenderer $renderer) {}

    /**
     * @param  array<int, array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}>  $pages  The pages of the snapshot, in its order.
     * @param  array<int, array{index: int, pageId: string, pageCount: int}>  $sections  The measures of every section, in the order of the snapshot.
     * @param  Closure(int): string  $chunk  The PDF bytes of the chunk of a section, by its index in the snapshot.
     * @return array{pdf: string, sheets: int} The assembled file and its sheet count.
     */
    public function merge(string $workspaceName, string $projectName, array $pages, array $sections, Closure $chunk): array
    {
        $cover = $this->render('pdf.knowledge-export-cover', [
            'title' => __('knowledge_export.document').' — '.$projectName,
            'labels' => KnowledgeExportDocument::labels(null),
            'workspace' => $workspaceName,
            'project' => $projectName,
            'extractedOnLabel' => __('knowledge_export.extracted_on'),
            'extractedOn' => KnowledgeExportDocument::extractedOn(),
            'exportedPages' => KnowledgeExportDocument::exportedPages(count($pages)),
        ]);

        [$summary, $summarySheets] = $this->summary($projectName, $pages, $sections, $cover->pageCount);

        $plan = KnowledgeExportMergePlan::make($pages, $sections, $summarySheets, $cover->pageCount);

        $overlay = $this->render('pdf.knowledge-export-overlay', [
            'title' => __('knowledge_export.document').' — '.$projectName,
            'header' => $projectName.' — '.__('knowledge_export.document'),
            'labels' => KnowledgeExportDocument::labels($plan->totalSheets),
            'sheetCount' => $plan->totalSheets,
        ]);

        if ($overlay->pageCount !== $plan->totalSheets) {
            throw new RuntimeException("La surcouche de pagination compte {$overlay->pageCount} feuilles pour un document de {$plan->totalSheets}.");
        }

        $pdf = new Fpdi;

        // Every sheet of the overlay becomes a template, imported once.
        $pdf->setSourceFile(StreamReader::createByString($overlay->pdf));
        $stamps = [];

        for ($sheet = 1; $sheet <= $plan->totalSheets; $sheet++) {
            $stamps[] = $pdf->importPage($sheet);
        }

        $laid = $this->lay($pdf, $cover->pdf, $stamps, 0, 1);

        if ($plan->glossaryIndex !== null) {
            $laid += $this->lay(
                $pdf,
                $chunk($plan->glossaryIndex),
                $stamps,
                $laid,
                $sections[$plan->glossaryIndex]['pageCount'],
                $plan->glossaryIndex,
            );
        }

        $laid += $this->lay($pdf, $summary, $stamps, $laid, $summarySheets);

        foreach ($sections as $index => $section) {
            if ($index === $plan->glossaryIndex) {
                continue;
            }

            $laid += $this->lay($pdf, $chunk($index), $stamps, $laid, $section['pageCount'], $index);
        }

        if ($laid !== $plan->totalSheets) {
            throw new RuntimeException("Le document assemblé compte {$laid} feuilles pour une pagination de {$plan->totalSheets}.");
        }

        return ['pdf' => $pdf->Output('S'), 'sheets' => $plan->totalSheets];
    }

    /**
     * The summary, rendered until the numbers it prints are those of its
     * own sheet count.
     *
     * @param  array<int, array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}>  $pages
     * @param  array<int, array{index: int, pageId: string, pageCount: int}>  $sections
     * @return array{0: string, 1: int} The summary as a PDF, and its sheet count.
     */
    private function summary(string $projectName, array $pages, array $sections, int $coverSheets): array
    {
        $guessed = 1;

        for ($attempt = 1; $attempt <= self::SUMMARY_ATTEMPTS; $attempt++) {
            $plan = KnowledgeExportMergePlan::make($pages, $sections, $guessed, $coverSheets);
            $rendering = $this->summaryRendering($projectName, $plan->toc);

            // The summary just rendered counted as many sheets as the
            // numbers it prints were computed for: they are the right ones.
            if ($rendering->pageCount === $guessed) {
                return [$rendering->pdf, $guessed];
            }

            $guessed = $rendering->pageCount;
        }

        // Not settled: a summary without numbers is right on every sheet,
        // whatever the pagination.
        $entries = array_map(
            fn (array $entry): array => [...$entry, 'number' => null],
            KnowledgeExportDocument::summary($pages)['entries'],
        );

        $rendering = $this->summaryRendering($projectName, $entries);

        return [$rendering->pdf, $rendering->pageCount];
    }

    /**
     * @param  list<array{id: string, title: string, depth: int, number: int|null}>  $toc
     */
    private function summaryRendering(string $projectName, array $toc): PdfRendering
    {
        return $this->render('pdf.knowledge-export-summary', [
            'title' => __('knowledge_export.contents').' — '.$projectName,
            'labels' => KnowledgeExportDocument::labels(null),
            'toc' => $toc,
            'tocIndentPt' => KnowledgeExportDocument::SUMMARY_INDENT_PT,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function render(string $view, array $data): PdfRendering
    {
        return $this->renderer->render(view($view, $data)->render());
    }

    /**
     * Lay every sheet of a document into the merged file, each one under
     * the stamp of its rank. A document that does not count the sheets
     * its measures announced would misalign the stamps: the assembly
     * stops here.
     *
     * @param  list<string>  $stamps  The overlay sheets.
     * @param  int  $before  The sheets already laid: where this document starts.
     * @param  int  $measured  The sheet count announced for this document.
     * @param  int|null  $section  The section of the snapshot this document is, when it is one.
     */
    private function lay(Fpdi $pdf, string $document, array $stamps, int $before, int $measured, ?int $section = null): int
    {
        $count = $pdf->setSourceFile(StreamReader::createByString($document));

        if ($count !== $measured) {
            $what = $section === null ? 'La préface' : "La section {$section}";

            throw new RuntimeException("{$what} compte {$count} feuilles pour {$measured} annoncées : les fichiers rendus ne correspondent pas aux mesures.");
        }

        for ($sheet = 1; $sheet <= $count; $sheet++) {
            $template = $pdf->importPage($sheet);
            $size = $pdf->getTemplateSize($template);

            if ($size === false) {
                throw new RuntimeException('Une feuille rendue est illisible : dimensions inconnues.');
            }

            $pdf->addPage($size['orientation'], [$size['width'], $size['height']]);
            $pdf->useTemplate($template, 0, 0, $size['width'], $size['height']);
            $pdf->useTemplate($stamps[$before + $sheet - 1], 0, 0, $size['width'], $size['height']);
        }

        return $count;
    }
}
