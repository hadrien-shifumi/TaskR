<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * The global pagination of an assembled knowledge export.
 *
 * The document reads: the cover, the glossary chunk of the snapshot when a
 * page names a glossary, the summary, then every other section in the
 * order of the snapshot — each starting on its own sheet. The sheet counts
 * of the cover, of the glossary and of every section are known before the
 * summary is rendered; the summary is the only part whose length depends
 * on the numbers it prints, so the caller measures it first and hands its
 * sheet count in. The plan is a pure arithmetic: its numbers are exact by
 * construction, never measured twice.
 */
final class KnowledgeExportMergePlan
{
    /**
     * @param  list<array{id: string, title: string, depth: int, number: int}>  $toc  The summary entries, glossary first, each with the global sheet where its page starts.
     * @param  int|null  $glossaryIndex  Position of the glossary chunk in the snapshot; null when no page names a glossary.
     * @param  int  $summarySheet  The global sheet where the summary starts.
     * @param  int  $prefaceSheets  The cover, the glossary and the summary together.
     * @param  list<int>  $sectionSheets  The global sheet where each section of the snapshot starts — the glossary's included, right after the cover.
     * @param  int  $totalSheets  The whole document.
     */
    public function __construct(
        public readonly array $toc,
        public readonly ?int $glossaryIndex,
        public readonly int $summarySheet,
        public readonly int $prefaceSheets,
        public readonly array $sectionSheets,
        public readonly int $totalSheets,
    ) {}

    /**
     * The global sheet of a heading of a section, from the sheet it
     * starts on inside its chunk.
     */
    public function sheetOf(int $sectionIndex, int $chunkSheet): int
    {
        return $this->sectionSheets[$sectionIndex] + $chunkSheet - 1;
    }

    /**
     * @param  array<int, array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}>  $pages  The pages of the snapshot, in its order.
     * @param  array<int, array{index: int, pageId: string, pageCount: int}>  $sections  The measures of every section, in the order of the snapshot.
     * @param  int  $summarySheets  The measured sheet count of the summary.
     * @param  int  $coverSheets  The measured sheet count of the cover.
     */
    public static function make(array $pages, array $sections, int $summarySheets, int $coverSheets = 1): self
    {
        if (count($sections) !== count($pages)) {
            throw new InvalidArgumentException('The measures must cover every page of the snapshot.');
        }

        $summary = KnowledgeExportDocument::summary($pages);
        $glossaryIndex = null;

        foreach ($sections as $index => $section) {
            if ($summary['glossary'] !== null && $section['pageId'] === $summary['glossary']['id']) {
                $glossaryIndex = $index;

                break;
            }
        }

        $glossarySheets = $glossaryIndex === null ? 0 : $sections[$glossaryIndex]['pageCount'];
        $summarySheet = $coverSheets + $glossarySheets + 1;
        $prefaceSheets = $coverSheets + $glossarySheets + $summarySheets;

        $sectionSheets = [];
        $lastSheet = $prefaceSheets;

        foreach ($sections as $index => $section) {
            if ($index === $glossaryIndex) {
                // The introduction: right after the cover, out of the body.
                $sectionSheets[$index] = $coverSheets + 1;

                continue;
            }

            // Each section opens its own sheet, right after the previous one.
            $sectionSheets[$index] = $lastSheet + 1;
            $lastSheet += $section['pageCount'];
        }

        $sheetOfPage = [];

        foreach ($sections as $index => $section) {
            $sheetOfPage[$section['pageId']] = $sectionSheets[$index];
        }

        $toc = array_map(
            function (array $entry) use ($sheetOfPage): array {
                if (! array_key_exists($entry['id'], $sheetOfPage)) {
                    throw new InvalidArgumentException("No measure for the page {$entry['id']}.");
                }

                return [...$entry, 'number' => $sheetOfPage[$entry['id']]];
            },
            $summary['entries'],
        );

        return new self($toc, $glossaryIndex, $summarySheet, $prefaceSheets, $sectionSheets, $lastSheet);
    }
}
