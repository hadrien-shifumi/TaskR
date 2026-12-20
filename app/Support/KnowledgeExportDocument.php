<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * The PDF document of one project's knowledge base: a cover, the glossary
 * page as an introduction when the project has one, a numbered summary,
 * then one section per page — each starting on its own sheet — under a
 * running header and numbered footers.
 *
 * The rendering engine cannot tell in advance on which sheet a section
 * will start. The document is therefore rendered twice: a measuring pass
 * reports where each section lands, the final pass prints those numbers
 * in the summary and the footers. The summary keeps the same sheets in
 * both passes (a row keeps its height whatever number it prints), so the
 * numbers measured are the numbers printed. Should the pagination not
 * settle, the summary is delivered with its links only.
 */
class KnowledgeExportDocument
{
    public const ANCHOR_PREFIX = 'page-';

    /** A glossary page: "Glossaire" or "Lexique" in its title, whatever the case. */
    private const GLOSSARY_TITLE_PATTERN = '~glossaire|lexique~i';

    /** Two renderings settle the numbers; the third one only confirms. */
    private const RENDERING_ATTEMPTS = 3;

    public const SUMMARY_INDENT_PT = 14;

    public function __construct(private readonly PdfRenderer $renderer) {}

    /**
     * The whole document as a PDF file.
     *
     * @param  array<int, array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}>  $pages  The project's pages, in document order.
     */
    public function pdf(string $workspaceName, string $projectName, array $pages): string
    {
        $summaryIds = array_column($pages, 'id');

        $printed = [];
        $printedTotal = null;

        for ($attempt = 1; $attempt <= self::RENDERING_ATTEMPTS; $attempt++) {
            $rendering = $this->renderer->render(
                $this->html($workspaceName, $projectName, $pages, $printed, $printedTotal),
                self::ANCHOR_PREFIX,
            );

            $measured = [];

            foreach ($summaryIds as $id) {
                if (isset($rendering->anchorPages[self::ANCHOR_PREFIX.$id])) {
                    $measured[$id] = $rendering->anchorPages[self::ANCHOR_PREFIX.$id];
                }
            }

            // The document just rendered printed numbers that are its own.
            if ($measured === $printed && $rendering->pageCount === $printedTotal) {
                return $rendering->pdf;
            }

            $printed = $measured;
            $printedTotal = $rendering->pageCount;
        }

        // Not settled: a summary without numbers and footers without a
        // total are right on every sheet, whatever the pagination.
        return $this->renderer
            ->render($this->html($workspaceName, $projectName, $pages, [], null), self::ANCHOR_PREFIX)
            ->pdf;
    }

    /**
     * The whole document as an HTML page.
     *
     * @param  array<int, array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}>  $pages  The project's pages, in document order.
     * @param  array<string, int>  $summaryNumbers  Sheet of each page, printed in the summary; empty on the measuring pass.
     */
    public function html(string $workspaceName, string $projectName, array $pages, array $summaryNumbers = [], ?int $totalPages = null): string
    {
        $summary = self::summary($pages);
        $body = [];

        foreach ($pages as $page) {
            if ($summary['glossary'] === null || $page['id'] !== $summary['glossary']['id']) {
                $body[] = self::section($page, $projectName);
            }
        }

        $toc = array_map(
            fn (array $entry): array => [...$entry, 'number' => $summaryNumbers[$entry['id']] ?? null],
            $summary['entries'],
        );

        return view('pdf.knowledge-export', [
            'title' => __('knowledge_export.document').' — '.$projectName,
            'header' => $projectName.' — '.__('knowledge_export.document'),
            'workspace' => $workspaceName,
            'project' => $projectName,
            'extractedOnLabel' => __('knowledge_export.extracted_on'),
            'extractedOn' => self::extractedOn(),
            'exportedPages' => self::exportedPages(count($pages)),
            'labels' => self::labels($totalPages),
            'glossary' => $summary['glossary'] === null ? null : self::section($summary['glossary'], $projectName),
            'toc' => $toc,
            'tocIndentPt' => self::SUMMARY_INDENT_PT,
            'pages' => $body,
            'totalPages' => $totalPages,
        ])->render();
    }

    /**
     * The entries of the summary: the glossary page first — it opens the
     * document as the introduction —, then every other page in the
     * document order, each at the depth it is read at. Shared with the
     * assembled export, whose summary prints the same pages at the same
     * indents, with the global sheet numbers.
     *
     * @param  array<int, array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}>  $pages
     * @return array{glossary: array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}|null, entries: list<array{id: string, title: string, depth: int}>}
     */
    public static function summary(array $pages): array
    {
        $glossary = self::glossaryOf($pages);
        $entries = [];
        $glossaryEntry = null;

        foreach ($pages as $page) {
            $isGlossary = $glossary !== null && $page['id'] === $glossary['id'];

            // A child of the glossary stays in the body, listed at the depth
            // it is read at — its parent is printed earlier, as the intro.
            $underGlossary = $glossary !== null && in_array($glossary['id'], $page['ancestorIds'], true);
            $entry = [
                'id' => $page['id'],
                'title' => $page['title'],
                'depth' => $isGlossary ? 0 : count($page['ancestors']) - ($underGlossary ? 1 : 0),
            ];

            if ($isGlossary) {
                $glossaryEntry = $entry;

                continue;
            }

            $entries[] = $entry;
        }

        if ($glossaryEntry !== null) {
            array_unshift($entries, $glossaryEntry);
        }

        return ['glossary' => $glossary, 'entries' => $entries];
    }

    /**
     * The labels the document prints, in the language of the requester.
     *
     * @param  int|null  $totalSheets  The total printed after each sheet number; null while the document is still being measured.
     * @return array{document: string, glossary: string, contents: string, pageCount: string, page: string, pageOf: string}
     */
    public static function labels(?int $totalSheets): array
    {
        return [
            'document' => __('knowledge_export.document'),
            'glossary' => __('knowledge_export.glossary'),
            'contents' => __('knowledge_export.contents'),
            'pageCount' => __('knowledge_export.page_count'),
            'page' => __('knowledge_export.page'),
            'pageOf' => __('knowledge_export.page_of', ['total' => $totalSheets]),
        ];
    }

    /**
     * The extraction date, as the cover prints it: the moment the document
     * is produced.
     */
    public static function extractedOn(): string
    {
        return CarbonImmutable::now()->locale(app()->getLocale())->isoFormat('LL');
    }

    /**
     * The number of exported pages, counted aloud on the cover.
     */
    public static function exportedPages(int $count): string
    {
        return __($count === 1 ? 'knowledge_export.cover_pages' : 'knowledge_export.cover_pages_plural', ['count' => $count]);
    }

    /**
     * The first page of the document order whose title names a glossary.
     *
     * @param  array<int, array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}>  $pages
     * @return array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}|null
     */
    private static function glossaryOf(array $pages): ?array
    {
        foreach ($pages as $page) {
            if (self::isGlossaryTitle($page['title'])) {
                return $page;
            }
        }

        return null;
    }

    /**
     * Whether a page title names a glossary ("Glossaire", "Lexique"),
     * whatever the case. The queued export renders those pages with the
     * same glossary variant as this document, so the merge can place them
     * in the preface without re-rendering them.
     */
    public static function isGlossaryTitle(string $title): bool
    {
        return preg_match(self::GLOSSARY_TITLE_PATTERN, $title) === 1;
    }

    /**
     * A page ready for the template: its body rendered, its breadcrumb
     * spelled out (the project, then every ancestor; the title comes as
     * the section heading right below, it is not repeated). Shared with
     * the queued jobs, which render each section of the asynchronous
     * export with the exact same rule.
     *
     * @param  array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}  $page
     * @return array{id: string, title: string, html: string, breadcrumb: string}
     */
    public static function section(array $page, string $projectName): array
    {
        return [
            'id' => $page['id'],
            'title' => $page['title'],
            'html' => SafeMarkdown::toHtml($page['body'], $page['title']),
            'breadcrumb' => implode(' › ', [$projectName, ...$page['ancestors']]),
        ];
    }
}
