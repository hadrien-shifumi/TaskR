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
    private const ANCHOR_PREFIX = 'page-';

    /** A glossary page: "Glossaire" or "Lexique" in its title, whatever the case. */
    private const GLOSSARY_TITLE_PATTERN = '~glossaire|lexique~i';

    /** Two renderings settle the numbers; the third one only confirms. */
    private const RENDERING_ATTEMPTS = 3;

    private const SUMMARY_INDENT_PT = 14;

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
        $glossary = self::glossaryOf($pages);
        $body = [];
        $summary = [];
        $glossaryEntry = null;

        foreach ($pages as $page) {
            $isGlossary = $glossary !== null && $page['id'] === $glossary['id'];

            // A child of the glossary stays in the body, listed at the depth
            // it is read at — its parent is printed earlier, as the intro.
            $underGlossary = $glossary !== null && in_array($glossary['id'], $page['ancestorIds'], true);
            $entry = [
                'id' => $page['id'],
                'title' => $page['title'],
                'number' => $summaryNumbers[$page['id']] ?? null,
                'depth' => $isGlossary ? 0 : count($page['ancestors']) - ($underGlossary ? 1 : 0),
            ];

            if ($isGlossary) {
                $glossaryEntry = $entry;

                continue;
            }

            $summary[] = $entry;
            $body[] = self::section($page, $projectName);
        }

        if ($glossaryEntry !== null) {
            array_unshift($summary, $glossaryEntry);
        }

        $count = count($pages);

        return view('pdf.knowledge-export', [
            'title' => __('knowledge_export.document').' — '.$projectName,
            'header' => $projectName.' — '.__('knowledge_export.document'),
            'workspace' => $workspaceName,
            'project' => $projectName,
            'extractedOnLabel' => __('knowledge_export.extracted_on'),
            'extractedOn' => CarbonImmutable::now()->locale(app()->getLocale())->isoFormat('LL'),
            'exportedPages' => __($count === 1 ? 'knowledge_export.cover_pages' : 'knowledge_export.cover_pages_plural', ['count' => $count]),
            'labels' => [
                'document' => __('knowledge_export.document'),
                'glossary' => __('knowledge_export.glossary'),
                'contents' => __('knowledge_export.contents'),
                'pageCount' => __('knowledge_export.page_count'),
                'page' => __('knowledge_export.page'),
                'pageOf' => __('knowledge_export.page_of', ['total' => $totalPages]),
            ],
            'glossary' => $glossary === null ? null : self::section($glossary, $projectName),
            'toc' => $summary,
            'tocIndentPt' => self::SUMMARY_INDENT_PT,
            'pages' => $body,
            'totalPages' => $totalPages,
        ])->render();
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
            if (preg_match(self::GLOSSARY_TITLE_PATTERN, $page['title']) === 1) {
                return $page;
            }
        }

        return null;
    }

    /**
     * A page ready for the template: its body rendered, its breadcrumb
     * spelled out (the project, then every ancestor; the title comes as
     * the section heading right below, it is not repeated).
     *
     * @param  array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}  $page
     * @return array{id: string, title: string, html: string, breadcrumb: string}
     */
    private static function section(array $page, string $projectName): array
    {
        return [
            'id' => $page['id'],
            'title' => $page['title'],
            'html' => SafeMarkdown::toHtml($page['body'], $page['title']),
            'breadcrumb' => implode(' › ', [$projectName, ...$page['ancestors']]),
        ];
    }
}
