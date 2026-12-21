<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The chart views of the project health page are client-rendered (no SSR):
 * the contracts a browser scenario cannot read — FR/EN parity of the chart
 * texts, the tooltip and the legend every view shares — are asserted on the
 * sources, the way ExportUiTest pins the export hooks.
 */
class ProjectHealthChartsTest extends TestCase
{
    public function test_chart_i18n_keys_have_fr_en_parity(): void
    {
        $en = $this->stringLeaves($this->source(resource_path('js/i18n/en.ts')), ['projectHealth', 'charts']);
        $fr = $this->stringLeaves($this->source(resource_path('js/i18n/fr.ts')), ['projectHealth', 'charts']);

        // An empty namespace would make the parity vacuous.
        $this->assertNotEmpty($en, 'projectHealth.charts holds no text in en.ts.');
        $this->assertEqualsCanonicalizing(
            array_keys($en),
            array_keys($fr),
            'projectHealth.charts differs between en.ts and fr.ts.',
        );

        foreach (['en' => $en, 'fr' => $fr] as $locale => $leaves) {
            foreach ($leaves as $key => $value) {
                $this->assertNotSame('', trim($value), "projectHealth.charts.{$key} is empty in {$locale}.ts.");
            }
        }
    }

    public function test_chart_views_share_the_tooltip_style_and_the_legend_pattern(): void
    {
        $components = resource_path('js/components');

        // The tooltip look is one token-driven constant, the legend pattern
        // (colored dot + label + value) one component — both defined
        // outside the views.
        $this->assertStringContainsString('export const CHART_TOOLTIP_STYLE', $this->source($components.'/chart-tooltip-style.ts'));
        $this->assertStringContainsString('export function ChartLegend', $this->source($components.'/chart-legend.tsx'));

        // Every registered pane wears both: no inline tooltip style, no
        // hand-rolled legend list.
        preg_match_all('/from\s+\'\.\/([a-z0-9-]+-pane)\'/', $this->source($components.'/project-trends-views.ts'), $panes);

        $this->assertNotEmpty($panes[1], 'The chart view registry imports no pane.');

        foreach ($panes[1] as $pane) {
            $source = $this->source($components.'/'.$pane.'.tsx');

            $this->assertStringNotContainsString('const CHART_TOOLTIP_STYLE', $source, "{$pane} defines its own tooltip style.");
            $this->assertStringNotContainsString('contentStyle={{', $source, "{$pane} inlines its tooltip style.");
            $this->assertStringNotContainsString('<li', $source, "{$pane} hand-rolls a legend: legends go through ChartLegend.");
        }
    }

    private function source(string $path): string
    {
        self::assertFileExists($path);

        $contents = file_get_contents($path);

        self::assertNotFalse($contents, "Cannot read {$path}.");

        return $contents;
    }

    /**
     * Dotted keys and raw literal values of the string leaves of an object
     * literal, located by its property path in a TypeScript source.
     *
     * @param  list<string>  $path
     * @return array<string, string>
     */
    private function stringLeaves(string $source, array $path): array
    {
        $offset = 0;
        $limit = strlen($source);

        foreach ($path as $segment) {
            $body = $this->objectBody($source, $segment, $offset, $limit);

            if ($body === null) {
                return [];
            }

            [$offset, $limit] = $body;
        }

        return $this->leaves(substr($source, $offset, $limit - $offset), '');
    }

    /**
     * Bounds [start, end) of the body of an object literal property,
     * searched inside [from, limit).
     *
     * @return array{0: int, 1: int}|null
     */
    private function objectBody(string $source, string $property, int $from, int $limit): ?array
    {
        $found = preg_match('/\b'.preg_quote($property, '/').'\s*:\s*\{/', $source, $match, PREG_OFFSET_CAPTURE, $from);

        if ($found !== 1) {
            return null;
        }

        $open = $match[0][1] + strlen($match[0][0]) - 1;
        $close = $open < $limit ? $this->matchingBrace($source, $open) : null;

        return $close === null ? null : [$open + 1, $close];
    }

    /**
     * Index of the brace closing the one at $open, skipping string literals.
     */
    private function matchingBrace(string $source, int $open): ?int
    {
        $depth = 0;
        $quote = null;

        for ($index = $open, $length = strlen($source); $index < $length; $index++) {
            $char = $source[$index];

            if ($quote !== null) {
                if ($char === '\\') {
                    $index++;
                } elseif ($char === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($char === '"' || $char === "'" || $char === '`') {
                $quote = $char;
            } elseif ($char === '{') {
                $depth++;
            } elseif ($char === '}') {
                $depth--;

                if ($depth === 0) {
                    return $index;
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function leaves(string $body, string $prefix): array
    {
        $leaves = [];
        $offset = 0;

        while (preg_match('/([A-Za-z0-9_]+)\s*:\s*(\{|"((?:[^"\\\\]|\\\\.)*)")/s', $body, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $key = $prefix.$match[1][0];

            if ($match[2][0] === '{') {
                $open = $match[0][1] + strlen($match[0][0]) - 1;
                $close = $this->matchingBrace($body, $open);

                if ($close === null) {
                    break;
                }

                $leaves = [...$leaves, ...$this->leaves(substr($body, $open + 1, $close - $open - 1), $key.'.')];
                $offset = $close + 1;

                continue;
            }

            $leaves[$key] = $match[3][0];
            $offset = $match[0][1] + strlen($match[0][0]);
        }

        return $leaves;
    }
}
