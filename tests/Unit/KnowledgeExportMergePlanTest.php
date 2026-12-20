<?php

namespace Tests\Unit;

use App\Support\KnowledgeExportDocument;
use App\Support\KnowledgeExportMergePlan;
use Tests\TestCase;

/**
 * The global pagination of an assembled export, computed from the
 * measures the section jobs recorded: where every part of the document
 * starts, how many sheets the whole document counts, and the numbers the
 * summary prints. No rendering here — the measures are invented.
 */
class KnowledgeExportMergePlanTest extends TestCase
{
    private const GLOSSARY = '01KB000000000000000000000G';

    private const ROOT = '01KB000000000000000000000A';

    private const CHILD = '01KB000000000000000000000B';

    private const LAST = '01KB000000000000000000000C';

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->setLocale('fr');
    }

    /**
     * @param  list<string>  $ancestorIds
     * @return array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}
     */
    private function page(string $id, string $title, array $ancestorIds = []): array
    {
        return [
            'id' => $id,
            'title' => $title,
            'body' => 'Corps de la page.',
            'ancestors' => array_fill(0, count($ancestorIds), 'Ancêtre'),
            'ancestorIds' => $ancestorIds,
        ];
    }

    /**
     * The measures of a complete snapshot: one per page, in its order.
     *
     * @param  array<int, array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}>  $pages
     * @param  list<int>  $sheetCounts
     * @return list<array{index: int, pageId: string, pageCount: int, anchors: array<string, int>}>
     */
    private function sections(array $pages, array $sheetCounts): array
    {
        return array_map(
            fn (int $index): array => [
                'index' => $index,
                'pageId' => $pages[$index]['id'],
                'pageCount' => $sheetCounts[$index],
                'anchors' => ['page-'.$pages[$index]['id'] => 1],
            ],
            array_keys($pages),
        );
    }

    /**
     * @param  array<int, array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}>  $pages
     * @param  list<int>  $sheetCounts
     */
    private function plan(array $pages, array $sheetCounts, int $summarySheets = 1, int $coverSheets = 1): KnowledgeExportMergePlan
    {
        return KnowledgeExportMergePlan::make($pages, $this->sections($pages, $sheetCounts), $summarySheets, $coverSheets);
    }

    /**
     * The summary as "title · sheet", in printed order.
     *
     * @param  list<array{id: string, title: string, depth: int, number: int}>  $toc
     * @return list<string>
     */
    private function printed(array $toc): array
    {
        return array_map(fn (array $entry): string => $entry['title'].' · '.$entry['number'], $toc);
    }

    public function test_the_preface_without_a_glossary_is_the_cover_then_the_summary(): void
    {
        $plan = $this->plan(
            [$this->page(self::ROOT, 'Racine'), $this->page(self::CHILD, 'Enfant', [self::ROOT])],
            [1, 1],
        );

        $this->assertNull($plan->glossaryIndex);
        $this->assertSame(2, $plan->summarySheet);
        $this->assertSame(2, $plan->prefaceSheets);
        $this->assertSame([3, 4], $plan->sectionSheets);
        $this->assertSame(4, $plan->totalSheets);
    }

    public function test_the_glossary_chunk_opens_right_after_the_cover_and_leaves_the_body(): void
    {
        $plan = $this->plan(
            [$this->page(self::GLOSSARY, 'Glossaire'), $this->page(self::ROOT, 'Racine'), $this->page(self::CHILD, 'Enfant')],
            [2, 1, 3],
        );

        // The glossary keeps its place of introduction: its two sheets
        // follow the cover, the summary comes next, the body follows.
        $this->assertSame(0, $plan->glossaryIndex);
        $this->assertSame([2, 5, 6], $plan->sectionSheets);
        $this->assertSame(4, $plan->summarySheet);
        $this->assertSame(4, $plan->prefaceSheets);
        $this->assertSame(8, $plan->totalSheets);
    }

    public function test_a_multi_sheet_summary_shifts_every_section(): void
    {
        $plan = $this->plan(
            [$this->page(self::ROOT, 'Racine'), $this->page(self::CHILD, 'Enfant')],
            [2, 1],
            summarySheets: 3,
        );

        $this->assertSame(2, $plan->summarySheet);
        $this->assertSame(4, $plan->prefaceSheets);
        $this->assertSame([5, 7], $plan->sectionSheets);
        $this->assertSame(7, $plan->totalSheets);
    }

    public function test_a_long_cover_is_counted_in_the_preface(): void
    {
        $plan = $this->plan(
            [$this->page(self::ROOT, 'Racine'), $this->page(self::CHILD, 'Enfant')],
            [1, 1],
            coverSheets: 2,
        );

        $this->assertSame(3, $plan->summarySheet);
        $this->assertSame(3, $plan->prefaceSheets);
        $this->assertSame([4, 5], $plan->sectionSheets);
        $this->assertSame(5, $plan->totalSheets);
    }

    public function test_the_summary_lists_the_glossary_first_then_every_page_at_its_global_sheet(): void
    {
        $plan = $this->plan(
            [
                $this->page(self::ROOT, 'Racine'),
                $this->page(self::GLOSSARY, 'Lexique métier', [self::ROOT]),
                $this->page(self::CHILD, 'Enfant', [self::ROOT]),
                $this->page(self::LAST, 'Sigles', [self::ROOT, self::GLOSSARY]),
            ],
            [1, 2, 1, 1],
        );

        // The glossary leads at the root level; a page under the glossary
        // is read one level up, exactly like the synchronous document.
        $this->assertSame(
            ['Lexique métier · 2', 'Racine · 5', 'Enfant · 6', 'Sigles · 7'],
            $this->printed($plan->toc),
        );
        $this->assertSame([0, 0, 1, 1], array_column($plan->toc, 'depth'));
        $this->assertSame(
            [self::GLOSSARY, self::ROOT, self::CHILD, self::LAST],
            array_column($plan->toc, 'id'),
        );
    }

    public function test_a_heading_anchor_is_translated_to_its_global_sheet(): void
    {
        $plan = $this->plan(
            [$this->page(self::GLOSSARY, 'Glossaire'), $this->page(self::ROOT, 'Racine'), $this->page(self::CHILD, 'Enfant')],
            [2, 3, 1],
        );

        // A heading on the second sheet of a section counts from that
        // section's first sheet — the glossary's, right after the cover.
        $this->assertSame(5, $plan->sheetOf(1, 1));
        $this->assertSame(6, $plan->sheetOf(1, 2));
        $this->assertSame(3, $plan->sheetOf(0, 2));
    }

    public function test_the_summary_numbers_follow_the_summary_length(): void
    {
        $pages = [$this->page(self::ROOT, 'Racine'), $this->page(self::CHILD, 'Enfant')];

        $oneSheet = $this->plan($pages, [1, 1]);
        $twoSheets = $this->plan($pages, [1, 1], summarySheets: 2);

        $this->assertSame(['Racine · 3', 'Enfant · 4'], $this->printed($oneSheet->toc));
        $this->assertSame(['Racine · 4', 'Enfant · 5'], $this->printed($twoSheets->toc));
    }

    public function test_the_summary_rules_are_those_of_the_synchronous_document(): void
    {
        // A root, a glossary under it, a child of the glossary, and a
        // page outside: the same order, the same indents as the document
        // rendered in one piece.
        $pages = [
            $this->page(self::ROOT, 'Racine'),
            $this->page(self::GLOSSARY, 'Lexique métier', [self::ROOT]),
            $this->page(self::CHILD, 'Enfant', [self::GLOSSARY]),
            $this->page(self::LAST, 'Zébre'),
        ];

        $plan = $this->plan($pages, [1, 1, 1, 1]);

        $html = $this->app->make(KnowledgeExportDocument::class)->html('Studio Nova', 'Site vitrine', $pages);

        preg_match_all('~<td class="toc-title" style="padding-left: (\d+)pt">\s*<a href="#page-([^"]+)">([^<]+)</a>~', $html, $synchronous, PREG_SET_ORDER);

        $this->assertCount(4, $synchronous);
        $this->assertSame(
            array_map(fn (array $entry): array => [$entry[2], $entry[3], (int) $entry[1] / 14], $synchronous),
            array_map(fn (array $entry): array => [$entry['id'], $entry['title'], $entry['depth']], $plan->toc),
            'The assembled summary lists the same pages, in the same order, at the same depth.',
        );
    }
}
