<?php

namespace Tests\Unit;

use App\Support\KnowledgeExportDocument;
use App\Support\PdfRenderer;
use App\Support\PdfRendering;
use Carbon\CarbonImmutable;
use Tests\Support\PdfText;
use Tests\TestCase;

/**
 * The document of one project: what the HTML carries, and what the PDF
 * made of it really shows. The PDF side is read back from the file
 * (PdfText): a summary entry numbered with the wrong sheet, a footer
 * missing on a sheet, a table row lost at a page break or an accent
 * the font cannot draw all fail here.
 */
class KnowledgeExportDocumentTest extends TestCase
{
    private const FIRST_PAGE = '01KB000000000000000000000A';

    private const SECOND_PAGE = '01KB000000000000000000000B';

    private const THIRD_PAGE = '01KB000000000000000000000C';

    private const REPLACEMENT_CHARACTER = "\u{FFFD}";

    protected function setUp(): void
    {
        parent::setUp();

        // The cover carries the extraction date: pin it, with the locale.
        $this->app->setLocale('fr');
        $this->travelTo(new CarbonImmutable('2026-12-05 10:00:00', 'UTC'));
    }

    /**
     * @param  list<string>  $ancestors
     * @return array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}
     */
    private function page(string $id, string $title, string $body = 'Corps de la page.', array $ancestors = []): array
    {
        return [
            'id' => $id,
            'title' => $title,
            'body' => $body,
            'ancestors' => $ancestors,
            'ancestorIds' => array_fill(0, count($ancestors), '01KB00000000000000000000ZZ'),
        ];
    }

    /**
     * A root, its child, and a grandchild that happens to be a glossary.
     *
     * @return list<array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}>
     */
    private function threePages(): array
    {
        return [
            $this->page(self::FIRST_PAGE, 'Racine', "# Racine\n\nLe corps de la racine."),
            $this->page(self::SECOND_PAGE, 'Enfant', 'Le corps de **l\'enfant**.', ['Racine']),
            $this->page(self::THIRD_PAGE, 'Lexique des sigles', 'Le vocabulaire.', ['Racine', 'Enfant']),
        ];
    }

    /**
     * @param  array<int, array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}>  $pages
     */
    private function html(array $pages, string $project = 'Site vitrine'): string
    {
        return $this->document()->html('Studio Nova', $project, $pages);
    }

    /** The document as the application wires it. */
    private function document(): KnowledgeExportDocument
    {
        return $this->app->make(KnowledgeExportDocument::class);
    }

    /**
     * The markup of one page's section, from its anchor to its close.
     */
    private function section(string $html, string $pageId): string
    {
        $start = strpos($html, 'id="page-'.$pageId.'"');

        $this->assertIsInt($start, "The document must carry the section of page {$pageId}.");

        $end = strpos($html, '</section>', $start);

        $this->assertIsInt($end);

        return substr($html, $start, $end - $start);
    }

    /**
     * @param  array<int, array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}>  $pages
     */
    private function pdf(array $pages, string $project = 'Site vitrine'): string
    {
        return $this->document()->pdf('Studio Nova', $project, $pages);
    }

    /**
     * The lines of every sheet of the PDF.
     *
     * @param  array<int, array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}>  $pages
     * @return list<string>
     */
    private function sheets(array $pages, string $project = 'Site vitrine'): array
    {
        return PdfText::sheets($this->pdf($pages, $project));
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
     * The sheet (1-based) carrying a title as its own line.
     *
     * @param  list<string>  $sheets
     */
    private function sheetOf(array $sheets, string $line): ?int
    {
        foreach ($sheets as $index => $sheet) {
            if (in_array($line, explode("\n", $sheet), true)) {
                return $index + 1;
            }
        }

        return null;
    }

    // ── The HTML ─────────────────────────────────────────────────────────

    public function test_opens_with_a_cover_naming_the_project_the_workspace_the_date_and_the_page_count(): void
    {
        $html = $this->html($this->threePages());

        $this->assertMatchesRegularExpression('~<section class="cover">~', $html);
        $this->assertStringContainsString('<h1 class="cover-title">Site vitrine</h1>', $html);
        $this->assertStringContainsString('<p class="cover-document">Studio Nova</p>', $html);
        $this->assertStringContainsString('<td>5 décembre 2026</td>', $html);
        $this->assertStringContainsString('<td>3 pages de connaissance exportées</td>', $html);
    }

    public function test_counts_a_single_exported_page_in_the_singular(): void
    {
        $html = $this->html([$this->page(self::FIRST_PAGE, 'Seule')]);

        $this->assertStringContainsString('1 page de connaissance exportée', $html);
    }

    public function test_prints_one_section_per_page_in_the_tree_order(): void
    {
        $html = $this->html($this->threePages());

        // One section per page — the glossary one as the introduction,
        // then every other page in the tree order, after the summary.
        $this->assertMatchesRegularExpression(
            '~<section class="kb-page kb-glossary" id="page-'.self::THIRD_PAGE.'">.*<section class="toc">.*<section class="kb-page" id="page-'.self::FIRST_PAGE.'">.*<section class="kb-page" id="page-'.self::SECOND_PAGE.'">~s',
            $html,
        );
        $this->assertSame(3, preg_match_all('~<section class="kb-page~', $html));
    }

    public function test_gives_each_page_its_breadcrumb_its_title_and_its_rendered_body(): void
    {
        $html = $this->html($this->threePages());

        $second = $this->section($html, self::SECOND_PAGE);

        $this->assertStringContainsString('Site vitrine › Racine', $second);
        $this->assertStringContainsString('<h1 class="kb-title">Enfant</h1>', $second);
        $this->assertStringContainsString('Le corps de <strong>l\'enfant</strong>.', $second);
    }

    public function test_does_not_repeat_the_title_when_the_body_opens_with_it(): void
    {
        $html = $this->html($this->threePages());

        $first = $this->section($html, self::FIRST_PAGE);

        // "Racine" is the page title, and its body opens with the same
        // heading: the section carries it once, as its own heading.
        $this->assertStringNotContainsString('<h2>Racine</h2>', $first);
        $this->assertStringContainsString('<p>Le corps de la racine.</p>', $first);
        $this->assertSame(1, preg_match_all('~>Racine<~', $first));
    }

    public function test_escapes_the_page_titles_and_bodies_into_the_markup(): void
    {
        $pages = [
            $this->page(self::FIRST_PAGE, 'A <b>gras</b> & "fort"', 'Corps & <i>italique</i>'),
            $this->page(self::SECOND_PAGE, 'Enfant', 'Corps.', ['A <b>gras</b> & "fort"']),
        ];

        $html = $this->html($pages);

        $this->assertStringContainsString('<h1 class="kb-title">A &lt;b&gt;gras&lt;/b&gt; &amp; &quot;fort&quot;</h1>', $html);
        $this->assertStringContainsString('<p class="kb-breadcrumb">Site vitrine › A &lt;b&gt;gras&lt;/b&gt; &amp; &quot;fort&quot;</p>', $html);
        $this->assertStringContainsString('<p>Corps &amp; &lt;i&gt;italique&lt;/i&gt;</p>', $html);
        $this->assertStringNotContainsString('<b>gras</b>', $html);
    }

    public function test_moves_the_first_glossary_page_to_the_introduction_and_prints_it_once(): void
    {
        // "Glossaire" or "Lexique", whatever the case: the first one in the
        // document order becomes the introduction.
        $pages = [
            $this->page(self::FIRST_PAGE, 'Zodiaque'),
            $this->page(self::SECOND_PAGE, 'LEXIQUE métier', 'Le vocabulaire du métier.'),
            $this->page(self::THIRD_PAGE, 'Glossaire général', 'Le glossaire général.'),
        ];

        $html = $this->html($pages);

        $this->assertMatchesRegularExpression('~<section class="kb-page kb-glossary" id="page-'.self::SECOND_PAGE.'">~', $html);
        $this->assertSame(1, preg_match_all('~id="page-'.self::SECOND_PAGE.'"~', $html), 'The glossary is printed once.');
        $this->assertStringContainsString('Le vocabulaire du métier.', $html);

        // The introduction comes before the summary, the other pages after.
        $glossary = strpos($html, 'id="page-'.self::SECOND_PAGE.'"');
        $summary = strpos($html, '<section class="toc"');
        $body = strpos($html, 'id="page-'.self::FIRST_PAGE.'"');

        $this->assertIsInt($glossary);
        $this->assertIsInt($summary);
        $this->assertIsInt($body);
        $this->assertLessThan($summary, $glossary);
        $this->assertLessThan($body, $summary);
    }

    public function test_names_the_introduction_with_the_glossary_label(): void
    {
        $html = $this->html([$this->page(self::FIRST_PAGE, 'Glossaire')]);

        $this->assertStringContainsString('<p class="kb-kicker">Lexique</p>', $html);
    }

    public function test_goes_without_an_introduction_when_no_page_is_a_glossary(): void
    {
        $html = $this->html([
            $this->page(self::FIRST_PAGE, 'Lexicographie'),  // contains neither word
            $this->page(self::SECOND_PAGE, 'Racine'),
        ]);

        $this->assertStringNotContainsString('<section class="kb-page kb-glossary"', $html);
        $this->assertStringNotContainsString('<p class="kb-kicker">', $html);
    }

    public function test_lists_every_page_in_the_summary_with_a_link_to_its_section(): void
    {
        $pages = $this->threePages();

        $html = $this->html($pages);

        $this->assertStringContainsString('<section class="toc">', $html);
        $this->assertStringContainsString('<h1 class="toc-heading">Sommaire</h1>', $html);

        // The glossary leads, then the pages in the tree order; a child is
        // indented under its parent.
        $this->assertMatchesRegularExpression(
            '~<tr class="toc-entry">.*<a href="#page-'.self::THIRD_PAGE.'">Lexique des sigles</a>.*<tr class="toc-entry">.*<a href="#page-'.self::FIRST_PAGE.'">Racine</a>.*<tr class="toc-entry">.*<a href="#page-'.self::SECOND_PAGE.'">Enfant</a>~s',
            $html,
        );
        $this->assertSame(3, preg_match_all('~<a href="#page-~', $html));
    }

    public function test_indents_the_summary_entries_by_depth(): void
    {
        $html = $this->html($this->threePages());

        preg_match_all('~<td class="toc-title" style="padding-left: (\d+)pt">~', $html, $indents);

        // Lexique des sigles (depth 0 in the document), Racine (root), Enfant (child).
        $this->assertSame(['0', '0', '14'], $indents[1]);
    }

    public function test_translates_the_labels_into_english(): void
    {
        $this->app->setLocale('en');

        $html = $this->document()->html('Studio Nova', 'Showcase', $this->threePages());

        $this->assertStringContainsString('<p class="cover-document">Studio Nova</p>', $html);
        $this->assertStringContainsString('<td>December 5, 2026</td>', $html);
        $this->assertStringContainsString('<td>3 knowledge pages exported</td>', $html);
        $this->assertStringContainsString('<h1 class="toc-heading">Contents</h1>', $html);
        $this->assertStringContainsString('<p class="kb-kicker">Glossary</p>', $html);
    }

    public function test_names_the_document_after_the_project(): void
    {
        $html = $this->html($this->threePages());

        $this->assertStringContainsString('<title>Base de connaissance — Site vitrine</title>', $html);
        $this->assertStringContainsString('Site vitrine — Base de connaissance', $html);
    }

    // ── The PDF ──────────────────────────────────────────────────────────

    public function test_numbers_the_summary_after_a_single_measuring_pass(): void
    {
        $renderer = new class extends PdfRenderer
        {
            /** @var list<string> */
            public array $rendered = [];

            public function render(string $html, string $anchorPrefix = ''): PdfRendering
            {
                $this->rendered[] = $html;

                return parent::render($html, $anchorPrefix);
            }
        };

        $pdf = (new KnowledgeExportDocument($renderer))->pdf('Studio Nova', 'Site vitrine', $this->threePages());

        // A measuring pass without numbers, then the document itself.
        $this->assertCount(2, $renderer->rendered);
        $this->assertStringContainsString('<td class="toc-page"></td>', $renderer->rendered[0]);
        $this->assertStringNotContainsString(' sur 5', $renderer->rendered[0]);
        $this->assertStringContainsString('<td class="toc-page">4</td>', $renderer->rendered[1]);
        $this->assertStringContainsString(' sur 5', $renderer->rendered[1]);
        $this->assertStringContainsString('Page 1 sur 5', PdfText::sheets($pdf)[0]);
    }

    public function test_delivers_the_summary_with_its_links_only_when_the_pagination_never_settles(): void
    {
        $renderer = new class extends PdfRenderer
        {
            /** @var list<string> */
            public array $rendered = [];

            /** @var list<string> */
            public array $anchorIds = [];

            public function render(string $html, string $anchorPrefix = ''): PdfRendering
            {
                $this->rendered[] = $html;
                $attempt = count($this->rendered);

                // A document whose pagination would move every time.
                return new PdfRendering(
                    '%PDF-measure',
                    10 + $attempt,
                    array_fill_keys(array_map(fn (string $id): string => $anchorPrefix.$id, $this->anchorIds), $attempt),
                );
            }
        };
        $renderer->anchorIds = [self::FIRST_PAGE, self::SECOND_PAGE, self::THIRD_PAGE];

        $pdf = (new KnowledgeExportDocument($renderer))->pdf('Studio Nova', 'Site vitrine', $this->threePages());

        // Three numbered attempts, then a last rendering that prints no
        // number at all: never a wrong one.
        $this->assertCount(4, $renderer->rendered);
        $this->assertSame('%PDF-measure', $pdf);
        $this->assertStringContainsString(' sur 12', $renderer->rendered[2]);
        $this->assertStringContainsString('<td class="toc-page">2</td>', $renderer->rendered[2]);
        $this->assertStringContainsString('<td class="toc-page"></td>', $renderer->rendered[3]);
        $this->assertStringNotContainsString(' sur ', $renderer->rendered[3]);
        $this->assertStringContainsString('<a href="#page-'.self::FIRST_PAGE.'">Racine</a>', $renderer->rendered[3]);
    }

    public function test_numbers_the_summary_entries_with_the_sheet_where_each_page_starts(): void
    {
        $pages = $this->threePages();
        $pages[] = $this->page('01KB000000000000000000000D', 'Longue', str_repeat("Paragraphe de plusieurs mots pour remplir la feuille.\n\n", 60));
        $pages[] = $this->page('01KB000000000000000000000E', 'Dernière', 'Dernier corps.');

        $sheets = $this->sheets($pages);

        foreach ($pages as $page) {
            $starts = $this->sheetOf($sheets, $page['title']);
            $printed = $this->summaryNumber($sheets, $page['title']);

            $this->assertNotNull($starts, "The title of « {$page['title']} » must open a sheet.");
            $this->assertSame($starts, $printed, "The summary must send « {$page['title']} » to its sheet.");
        }

        // The long page spans several sheets: the next one still starts on
        // its own.
        $this->assertGreaterThan(
            $this->sheetOf($sheets, 'Longue') + 1,
            $this->sheetOf($sheets, 'Dernière'),
        );
    }

    public function test_numbers_every_sheet_with_its_rank_and_the_total(): void
    {
        $sheets = $this->sheets($this->threePages());

        // Cover, glossary, summary, then one sheet per page — no blank
        // sheet in between.
        $this->assertCount(5, $sheets);

        foreach ($sheets as $index => $sheet) {
            $rank = $index + 1;

            $this->assertStringContainsString("Page {$rank} sur 5", $sheet, "Sheet {$rank} must carry its number and the total.");
            $this->assertStringContainsString('Site vitrine — Base de connaissance', $sheet, "Sheet {$rank} must carry the running header.");
        }
    }

    public function test_renders_tables_code_task_lists_and_french_accents(): void
    {
        $body = <<<'MD'
        ## Éléments à vérifier

        | Référence | Montant | Validé |
        | :--- | ---: | :---: |
        | A1 | 1 200,50 € | oui |
        | B2 | 3,00 € | non |

        ```php
        $total = 1 200.50; // coût total — vérifié
        ```

        - [ ] À faire — bientôt
        - [x] Fait — hier
        - Puce ordinaire

        > « L'œuvre est dûe » — auteur inconnu…

        Texte en `code en ligne`, du ~~barré~~ et une [documentation](https://example.com/doc).
        MD;

        $sheets = $this->sheets([$this->page(self::FIRST_PAGE, 'Détails', $body)]);

        $all = implode("\n", $sheets);

        foreach ([
            'Éléments à vérifier',
            'Référence Montant Validé',
            'A1 1 200,50 € oui',
            'B2 3,00 € non',
            '$total = 1 200.50; // coût total — vérifié',
            '☐ À faire — bientôt',
            '☑ Fait — hier',
            'Puce ordinaire',
            '« L\'œuvre est dûe » — auteur inconnu…',
            'Texte en code en ligne, du barré et une documentation',
        ] as $expected) {
            $this->assertStringContainsString($expected, $all, "The PDF must show: {$expected}.");
        }

        $this->assertStringNotContainsString(self::REPLACEMENT_CHARACTER, $all, 'Every character must be drawable by the embedded font.');
    }

    public function test_wraps_the_long_code_lines_inside_the_sheet(): void
    {
        $lines = [];
        for ($i = 0; $i < 40; $i++) {
            $lines[] = sprintf('L%02d %s FIN%02d', $i, str_repeat('$variable = fonction("argument très long"); ', 6), $i);
        }
        $body = "```\n".implode("\n", $lines)."\n```";

        $sheets = $this->sheets([$this->page(self::FIRST_PAGE, 'Code', $body)]);
        $all = implode("\n", $sheets);

        // Every line reaches its last word: nothing is clipped at the right
        // edge of the sheet, the overflow continues on the next line.
        for ($i = 0; $i < 40; $i++) {
            $this->assertStringContainsString(sprintf('FIN%02d', $i), $all);
        }
    }

    public function test_continues_a_long_table_on_the_following_sheet(): void
    {
        $rows = [];
        for ($i = 0; $i < 90; $i++) {
            $rows[] = '| Ligne '.$i.' | Détail de la ligne '.$i.' |';
        }
        $body = "| Étape | Détail |\n| :--- | :--- |\n".implode("\n", $rows);

        $sheets = $this->sheets([$this->page(self::FIRST_PAGE, 'Plan', $body)]);

        $starts = $this->sheetOf($sheets, 'Plan');
        $lastRow = $this->sheetOf($sheets, 'Ligne 89 Détail de la ligne 89');

        $this->assertNotNull($starts);
        $this->assertNotNull($lastRow, 'The last row of the table must be printed.');
        $this->assertGreaterThan($starts, $lastRow, 'The table goes past the bottom of its first sheet.');
    }

    public function test_keeps_a_wide_table_inside_the_sheet(): void
    {
        $cells = implode(' | ', array_fill(0, 6, 'Une longue cellule de texte qui doit revenir à la ligne'));
        $body = '| '.implode(' | ', array_fill(0, 6, 'Colonne')).' |';
        $body .= "\n| ".implode(' | ', array_fill(0, 6, ':---')).' |';
        $body .= "\n| ".$cells.' |';

        $sheets = $this->sheets([$this->page(self::FIRST_PAGE, 'Large', $body)]);

        // Six columns of a long sentence fit the sheet: each cell wraps
        // inside its column instead of overflowing the right edge.
        $all = implode("\n", $sheets);

        $this->assertStringContainsString('Colonne Colonne Colonne Colonne Colonne Colonne', $all);
        $this->assertStringContainsString('revenir à la revenir à la revenir à la revenir à la revenir à la revenir à la', $all);
        $this->assertStringContainsString('ligne ligne ligne ligne ligne ligne', $all);
    }

    public function test_turns_the_summary_entries_into_links_to_their_sections(): void
    {
        $pdf = $this->pdf($this->threePages());

        // One internal link per summary entry, and no link to the outside.
        $this->assertSame(3, preg_match_all('~/Subtype\s*/Link~', $pdf));
        $this->assertSame(3, preg_match_all('~/S\s*/GoTo~', $pdf));
    }

    public function test_hands_a_valid_a4_pdf(): void
    {
        $pdf = $this->pdf($this->threePages());

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertMatchesRegularExpression('~/MediaBox \[0\.000 0\.000 59[58]\.\d+ 84[12]\.\d+\]~', $pdf);
    }
}
