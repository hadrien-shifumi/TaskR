<?php

namespace Tests\Support;

/**
 * Reads an assembled PDF back through PdfText.
 *
 * The merge engine draws every imported sheet as a form XObject: a page's
 * own content stream only invokes it (`/TPL1 Do`), so PdfText — which
 * reads the content stream of each page — finds no text there. This
 * helper inlines, in every page's content stream and in drawing order,
 * the streams of the XObjects that page invokes. The result is an
 * ordinary PDF whose text PdfText then reads exactly as it reads a
 * rendered document: same glyphs, same positions.
 */
final class AssembledPdf
{
    /**
     * The assembled document with every invoked XObject inlined, ready
     * for PdfText.
     */
    public static function flattened(string $pdf): string
    {
        return self::document(self::contents($pdf));
    }

    /**
     * The content stream of every sheet, in sheet order, with the streams
     * of the XObjects it invokes inlined where they are drawn. The text
     * runs sit there with the coordinates they are printed at.
     *
     * @return list<string>
     */
    public static function contents(string $pdf): array
    {
        $offsets = self::objectOffsets($pdf);
        $contents = [];

        foreach (self::sheetIds($pdf) as $sheetId) {
            $page = self::object($pdf, $offsets, $sheetId);

            // The resources of a page are either written inside it or
            // kept in an object of their own, shared by every page.
            $resources = $page;

            if (preg_match('~/Resources\s+(\d+)\s+0\s+R~', $page, $shared)) {
                $resources .= "\n".self::object($pdf, $offsets, (int) $shared[1]);
            }

            $content = '';

            if (preg_match_all('~/Contents\s+(\d+)\s+0\s+R~', $page, $streams)) {
                foreach ($streams[1] as $streamId) {
                    $content .= self::streamOf($pdf, $offsets, (int) $streamId) ?? '';
                }
            }

            $contents[] = self::inlined($content, $resources, $pdf, $offsets, []);
        }

        return $contents;
    }

    /**
     * A content stream where every `Do` is replaced by the stream of the
     * XObject it invokes, itself inlined.
     *
     * @param  array<int, array{0: int, 1: int}>  $offsets
     * @param  list<int>  $stack  The objects being inlined, against a cycle.
     */
    private static function inlined(string $content, string $resources, string $pdf, array $offsets, array $stack): string
    {
        return preg_replace_callback(
            '~/([A-Za-z0-9#+._-]+)\s+Do~',
            function (array $match) use ($resources, $pdf, $offsets, $stack): string {
                $name = preg_quote($match[1], '~');

                if (preg_match('~/'.$name.'\s+(\d+)\s+0\s+R~', $resources, $reference) !== 1) {
                    return '';
                }

                $objectId = (int) $reference[1];
                $object = self::object($pdf, $offsets, $objectId);
                $stream = self::streamOf($pdf, $offsets, $objectId) ?? '';

                // The resources of the invoked object complete the page's.
                $nested = in_array($objectId, $stack, true)
                    ? ''
                    : self::inlined($stream, $resources."\n".$object, $pdf, $offsets, [...$stack, $objectId]);

                return "\n".$nested."\n";
            },
            $content,
        ) ?? $content;
    }

    /**
     * An ordinary PDF carrying the given content streams, one sheet each.
     *
     * @param  list<string>  $contents
     */
    private static function document(array $contents): string
    {
        $pages = '';
        $kids = [];
        $next = 2;

        foreach ($contents as $content) {
            $kids[] = $next.' 0 R';
            $pages .= "{$next} 0 obj\n<</Type /Page /Parent 1 0 R /Contents ".($next + 1)." 0 R>>\nendobj\n";
            $next++;
            $pages .= "{$next} 0 obj\n<</Length ".strlen($content).">>\nstream\n{$content}\nendstream\nendobj\n";
            $next++;
        }

        return "%PDF-1.4\n1 0 obj\n<</Type /Pages /Kids [".implode(' ', $kids)."]>>\nendobj\n"
            .$pages
            ."trailer\n<</Root 1 0 R>>\n%%EOF\n";
    }

    /**
     * The ids of the page objects, in sheet order.
     *
     * @return list<int>
     */
    private static function sheetIds(string $pdf): array
    {
        if (preg_match('~/Type\s*/Pages\s*/Kids\s*\[([^\]]*)\]~s', $pdf, $kids) !== 1) {
            throw new \RuntimeException('The PDF carries no page tree.');
        }

        preg_match_all('~(\d+)\s+0\s+R~', $kids[1], $pageIds);

        return array_map(intval(...), array_unique($pageIds[1]));
    }

    /**
     * The decoded stream of an object, or null when it carries none.
     *
     * The stream is cut at its declared length: a compressed stream
     * whose last byte is a line break would lose it to a delimiter-based
     * reading, and fail to inflate.
     *
     * @param  array<int, array{0: int, 1: int}>  $offsets
     */
    private static function streamOf(string $pdf, array $offsets, int $objectId): ?string
    {
        $object = self::object($pdf, $offsets, $objectId);

        if (preg_match('~stream\r?\n~', $object, $opening, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $length = self::lengthOf($object, $pdf, $offsets);

        if ($length === null) {
            return null;
        }

        $data = substr($object, $opening[0][1] + strlen($opening[0][0]), $length);

        if (! str_contains($object, 'FlateDecode')) {
            return $data;
        }

        $inflated = @gzuncompress($data);

        return $inflated === false ? null : $inflated;
    }

    /**
     * The declared length of the object's stream, written in the object
     * itself or in the object it points at.
     *
     * @param  array<int, array{0: int, 1: int}>  $offsets
     */
    private static function lengthOf(string $object, string $pdf, array $offsets): ?int
    {
        if (preg_match('~/Length\s+(\d+)\s+0\s+R~', $object, $reference) === 1) {
            $object = self::object($pdf, $offsets, (int) $reference[1]);
        }

        return preg_match('~/Length\s+(\d+)~', $object, $length) === 1 ? (int) $length[1] : null;
    }

    /**
     * Where every object of the file starts and ends, by object id.
     *
     * @return array<int, array{0: int, 1: int}>
     */
    private static function objectOffsets(string $pdf): array
    {
        preg_match_all('~\n(\d+)\s+0\s+obj\n~', $pdf, $matches, PREG_OFFSET_CAPTURE);

        $offsets = [];

        foreach ($matches[1] as $index => [$objectId, $start]) {
            $offsets[(int) $objectId] = [$start, $matches[1][$index + 1][1] ?? strlen($pdf)];
        }

        return $offsets;
    }

    /**
     * @param  array<int, array{0: int, 1: int}>  $offsets
     */
    private static function object(string $pdf, array $offsets, int $objectId): string
    {
        if (! isset($offsets[$objectId])) {
            return '';
        }

        [$start, $end] = $offsets[$objectId];

        return substr($pdf, $start, $end - $start);
    }
}
