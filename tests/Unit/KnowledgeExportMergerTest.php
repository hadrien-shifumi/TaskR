<?php

namespace Tests\Unit;

use App\Support\KnowledgeExportDocument;
use App\Support\KnowledgeExportMerger;
use App\Support\PdfRenderer;
use App\Support\PdfRendering;
use Carbon\CarbonImmutable;
use RuntimeException;
use Tests\Support\AssembledPdf;
use Tests\Support\PdfText;
use Tests\TestCase;

/**
 * The assembly of an export: the cover, the glossary chunk, the summary
 * and the section chunks merged into one file, stamped on every sheet
 * with the running header and the global numbering. The merged file is
 * read back from its text: a sheet left out, a number off by one or a
 * header missing all show there.
 */
class KnowledgeExportMergerTest extends TestCase
{
    private const GLOSSARY = '01KB000000000000000000000G';

    private const ROOT = '01KB000000000000000000000A';

    private const CHILD = '01KB000000000000000000000B';

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->setLocale('fr');
        $this->travelTo(new CarbonImmutable('2026-12-05 10:00:00', 'UTC'));
    }

    /**
     * @param  list<string>  $ancestorIds
     * @return array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}
     */
    private function page(string $id, string $title, string $body = 'Le corps de la page.', array $ancestorIds = []): array
    {
        return [
            'id' => $id,
            'title' => $title,
            'body' => $body,
            'ancestors' => array_fill(0, count($ancestorIds), 'Ancêtre'),
            'ancestorIds' => $ancestorIds,
        ];
    }

    private function longBody(): string
    {
        return str_repeat("Un paragraphe de plusieurs mots pour remplir la feuille.\n\n", 80);
    }

    /**
     * Render the pages the way the section job leaves them on the tmp
     * disk: one chunk per page, with its measures.
     *
     * @param  array<int, array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}>  $pages
     * @return array{0: list<array{index: int, pageId: string, pageCount: int, anchors: array<string, int>}>, 1: list<string>}
     */
    private function chunks(array $pages, string $project = 'Site vitrine'): array
    {
        $renderer = new PdfRenderer;
        $sections = [];
        $chunks = [];

        foreach ($pages as $index => $page) {
            $rendering = $renderer->render(view('pdf.knowledge-export-section', [
                'section' => KnowledgeExportDocument::section($page, $project),
                'isGlossary' => KnowledgeExportDocument::isGlossaryTitle($page['title']),
                'glossaryLabel' => __('knowledge_export.glossary'),
            ])->render(), KnowledgeExportDocument::ANCHOR_PREFIX);

            $sections[] = [
                'index' => $index,
                'pageId' => $page['id'],
                'pageCount' => $rendering->pageCount,
                'anchors' => $rendering->anchorPages,
            ];
            $chunks[] = $rendering->pdf;
        }

        return [$sections, $chunks];
    }

    /**
     * Assemble the pages and read the file back.
     *
     * @param  array<int, array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}>  $pages
     * @param  list<array{index: int, pageId: string, pageCount: int, anchors: array<string, int>}>|null  $measures  The recorded measures, when they differ from a fresh rendering.
     * @return array{pdf: string, sheets: list<string>, measured: list<array{index: int, pageId: string, pageCount: int, anchors: array<string, int>}>}
     */
    private function merged(array $pages, ?PdfRenderer $renderer = null, ?array $measures = null, string $project = 'Site vitrine'): array
    {
        [$sections, $chunks] = $this->chunks($pages, $project);

        $result = (new KnowledgeExportMerger($renderer ?? new PdfRenderer))
            ->merge('Studio Nova', $project, $pages, $measures ?? $sections, fn (int $index): string => $chunks[$index]);

        return [
            'pdf' => $result['pdf'],
            'sheets' => PdfText::sheets(AssembledPdf::flattened($result['pdf'])),
            'measured' => $sections,
        ];
    }

    /**
     * The sheet (0-based) carrying a line.
     *
     * @param  list<string>  $sheets
     */
    private function sheetOf(array $sheets, string $line): int
    {
        foreach ($sheets as $index => $sheet) {
            if (in_array($line, explode("\n", $sheet), true)) {
                return $index;
            }
        }

        $this->fail("No sheet carries the line « {$line} ».");
    }

    /**
     * The number printed for a title in the summary.
     *
     * @param  list<string>  $sheets
     */
    private function summaryNumber(array $sheets, string $title): ?int
    {
        foreach ($sheets as $sheet) {
            if (preg_match('~^'.preg_quote($title, '~').' (\d+)$~m', $sheet, $match) === 1) {
                return (int) $match[1];
            }
        }

        return null;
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

    /**
     * Where every text run of every sheet is printed, sorted.
     *
     * @param  list<string>  $contents
     * @return list<list<string>>
     */
    private function sortedPositions(array $contents): array
    {
        return array_map(function (string $content): array {
            preg_match_all('~(-?[\d.]+)\s+(-?[\d.]+)\s+Td~', $content, $runs, PREG_SET_ORDER);

            $positions = array_map(fn (array $run): string => $run[1].' '.$run[2], $runs);
            sort($positions, SORT_STRING);

            return $positions;
        }, $contents);
    }

    public function test_the_free_merge_engine_reads_the_sheets_of_the_rendering_engine(): void
    {
        // The risk of the assembly, in one line: the free merge engine
        // must open the files the rendering engine writes, or nothing
        // below exists.
        $merged = $this->merged([$this->page(self::ROOT, 'Racine'), $this->page(self::CHILD, 'Enfant')]);

        $this->assertSame(
            [2, 3],
            [$this->sheetOf($merged['sheets'], 'Racine'), $this->sheetOf($merged['sheets'], 'Enfant')],
            'Cover, summary, then the two sections.',
        );
    }

    public function test_the_merged_document_counts_the_cover_the_chunks_and_the_summary(): void
    {
        $merged = $this->merged([
            $this->page(self::ROOT, 'Racine', $this->longBody()),
            $this->page(self::CHILD, 'Enfant'),
        ]);

        $this->assertGreaterThan(1, $merged['measured'][0]['pageCount'], 'The long page must span several sheets.');

        $expected = 1 + 1 + $merged['measured'][0]['pageCount'] + $merged['measured'][1]['pageCount'];

        $this->assertSame($expected, PdfText::sheetCount($merged['pdf']));
        $this->assertCount($expected, $merged['sheets']);
        $this->assertStringStartsWith('%PDF-1.', $merged['pdf']);
        $this->assertStringContainsString('/MediaBox [0 0 595.28 841.89]', $merged['pdf']);
    }

    public function test_every_sheet_carries_the_running_header_and_its_global_number(): void
    {
        $merged = $this->merged([
            $this->page(self::ROOT, 'Racine', $this->longBody()),
            $this->page(self::CHILD, 'Enfant'),
        ]);

        $this->assertGreaterThan(4, count($merged['sheets']));
        $total = count($merged['sheets']);

        foreach ($merged['sheets'] as $index => $sheet) {
            $rank = $index + 1;

            $this->assertStringContainsString('Site vitrine — Base de connaissance', $sheet, "Sheet {$rank} must carry the running header.");
            $this->assertStringContainsString("Page {$rank} sur {$total}", $sheet, "Sheet {$rank} must carry its number and the total.");

            preg_match_all('~Page (\d+) sur \d+~', $sheet, $numbers);
            $this->assertSame(["{$rank}"], $numbers[1], "Sheet {$rank} must carry its number only.");
        }
    }

    public function test_the_header_and_the_footer_are_stamped_in_the_language_of_the_document(): void
    {
        $this->app->setLocale('en');

        $merged = $this->merged(
            [$this->page(self::ROOT, 'Racine'), $this->page(self::CHILD, 'Enfant')],
            project: 'Showcase',
        );

        $this->assertCount(4, $merged['sheets']);
        $this->assertStringContainsString('Showcase — Knowledge base', $merged['sheets'][0]);
        $this->assertStringContainsString('Page 1 of 4', $merged['sheets'][0]);
        $this->assertStringContainsString('Contents', $merged['sheets'][1]);
        $this->assertStringContainsString('Page 4 of 4', $merged['sheets'][3]);
    }

    public function test_the_glossary_chunk_sits_between_the_cover_and_the_summary(): void
    {
        $merged = $this->merged([
            $this->page(self::GLOSSARY, 'Glossaire', 'Terme : définition.'),
            $this->page(self::ROOT, 'Racine'),
        ]);

        // Cover, glossary, summary, then the body — in this order.
        $this->assertSame(0, $this->sheetOf($merged['sheets'], 'Studio Nova'));
        $this->assertSame(1, $this->sheetOf($merged['sheets'], 'Glossaire'));
        $this->assertSame(2, $this->sheetOf($merged['sheets'], 'Sommaire'));
        $this->assertSame(3, $this->sheetOf($merged['sheets'], 'Racine'));

        $this->assertStringContainsString('LEXIQUE', $merged['sheets'][1]);
        $this->assertSame(2, $this->summaryNumber($merged['sheets'], 'Glossaire'));
        $this->assertSame(4, $this->summaryNumber($merged['sheets'], 'Racine'));
        $this->assertSame(1, preg_match_all('~Terme : définition\.~', implode("\n", $merged['sheets'])));
    }

    public function test_the_summary_numbers_settle_when_the_summary_spans_several_sheets(): void
    {
        $renderer = new class extends PdfRenderer
        {
            /** @var list<string> */
            public array $summaries = [];

            public function render(string $html, string $anchorPrefix = ''): PdfRendering
            {
                if (str_contains($html, '<section class="toc">')) {
                    $this->summaries[] = $html;
                }

                return parent::render($html, $anchorPrefix);
            }
        };

        $pages = [];

        for ($i = 0; $i < 40; $i++) {
            $pages[] = $this->page(sprintf('01KB%022d', $i), 'Page '.$i);
        }

        $merged = $this->merged($pages, $renderer);

        // The summary overflows its first sheet: the numbers printed for a
        // one-sheet summary were one short, a second rendering prints the
        // right ones — and no third one is needed.
        $this->assertCount(2, $renderer->summaries);
        $this->assertSame(3, $this->sheetOf($merged['sheets'], 'Page 0'), 'The summary takes two sheets.');
        $this->assertCount(43, $merged['sheets']);

        foreach ($pages as $page) {
            $this->assertSame(
                $this->sheetOf($merged['sheets'], $page['title']) + 1,
                $this->summaryNumber($merged['sheets'], $page['title']),
                "The summary must send « {$page['title']} » to its sheet.",
            );
        }
    }

    public function test_a_summary_that_never_settles_is_delivered_without_numbers(): void
    {
        $renderer = new class extends PdfRenderer
        {
            /** @var list<string> */
            public array $summaries = [];

            public function render(string $html, string $anchorPrefix = ''): PdfRendering
            {
                // A summary whose length depends on the numbers it prints:
                // two sheets when the body starts at 3, one sheet when it
                // starts at 4. No guess ever matches what is measured.
                if (str_contains($html, '<section class="toc">')) {
                    $this->summaries[] = $html;

                    $extra = str_contains($html, '<td class="toc-page">3</td>') ? "\n".'<div style="page-break-before: always"></div>' : '';

                    return parent::render(str_replace('</body>', $extra.'</body>', $html), $anchorPrefix);
                }

                return parent::render($html, $anchorPrefix);
            }
        };

        $merged = $this->merged([$this->page(self::ROOT, 'Racine'), $this->page(self::CHILD, 'Enfant')], $renderer);

        // Three numbered attempts, then a summary that prints no number at
        // all: never a wrong one. The document itself stays exact.
        $this->assertCount(4, $renderer->summaries);
        $this->assertStringContainsString('<td class="toc-page"></td>', $renderer->summaries[3]);
        $this->assertStringNotContainsString('<td class="toc-page">3</td>', $renderer->summaries[3]);

        $this->assertCount(4, $merged['sheets']);
        $this->assertStringContainsString('Sommaire', $merged['sheets'][1]);
        $this->assertDoesNotMatchRegularExpression('~^Racine \d+$~m', $merged['sheets'][1]);
        $this->assertStringContainsString('Racine', $merged['sheets'][1]);

        foreach ($merged['sheets'] as $index => $sheet) {
            $this->assertStringContainsString('Page '.($index + 1).' sur 4', $sheet);
        }
    }

    public function test_a_chunk_that_does_not_match_its_measured_sheets_fails_the_assembly(): void
    {
        [$sections] = $this->chunks([$this->page(self::ROOT, 'Racine', $this->longBody())]);
        $this->assertGreaterThan(1, $sections[0]['pageCount']);

        // The measure says one sheet, the chunk holds several: the stamped
        // numbering would run short of the document.
        $sections[0]['pageCount'] = 1;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('feuilles');

        $this->merged([$this->page(self::ROOT, 'Racine', $this->longBody())], measures: $sections);
    }

    public function test_every_sheet_reads_and_sits_like_the_synchronous_document(): void
    {
        $pages = [
            $this->page(self::GLOSSARY, 'Lexique métier', 'Le vocabulaire du métier.'),
            $this->page(self::ROOT, 'Racine', "## Sous-titre\n\n".$this->longBody()),
            $this->page(self::CHILD, 'Enfant', 'Le corps de l\'enfant.', [self::ROOT]),
        ];

        $merged = $this->merged($pages);
        $synchronous = $this->app->make(KnowledgeExportDocument::class)->pdf('Studio Nova', 'Site vitrine', $pages);

        $this->assertSame(
            $this->sortedLines(PdfText::sheets($synchronous)),
            $this->sortedLines($merged['sheets']),
            'Every sheet carries the lines of the document rendered in one piece.',
        );
        $this->assertSame(
            $this->sortedPositions(AssembledPdf::contents($synchronous)),
            $this->sortedPositions(AssembledPdf::contents($merged['pdf'])),
            'Every text run is printed where the document rendered in one piece prints it.',
        );
    }
}
