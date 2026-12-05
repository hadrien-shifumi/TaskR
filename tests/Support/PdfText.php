<?php

namespace Tests\Support;

/**
 * Reads the text of a PDF back, sheet by sheet.
 *
 * The export's PDF cannot be opened with an external tool inside the test
 * suite, so the file is decoded directly: every sheet's content stream is
 * inflated, and its text runs are regrouped into lines in drawing order.
 * The rendering engine writes each glyph as its Unicode code point on two
 * bytes, so the text comes back verbatim — accents and symbols included,
 * and a character the font cannot draw surfaces as the Unicode
 * replacement character.
 *
 * Only what the rendering engine produces is covered. A change of engine,
 * or of the way it encodes text, fails loudly here (empty text) instead of
 * letting the assertions pass on nothing.
 */
final class PdfText
{
    /**
     * The lines of every sheet, in sheet order.
     *
     * @return list<string> one entry per sheet: its lines joined by newlines
     */
    public static function sheets(string $pdf): array
    {
        return array_map(
            fn (string $content): string => implode("\n", self::lines($content)),
            self::pageContents($pdf),
        );
    }

    /**
     * The number of sheets, read from the page tree of the file.
     */
    public static function sheetCount(string $pdf): int
    {
        return count(self::pageContents($pdf));
    }

    /**
     * The inflated content stream of every sheet, in sheet order.
     *
     * @return list<string>
     */
    private static function pageContents(string $pdf): array
    {
        preg_match('~/Type\s*/Pages\s*/Kids\s*\[([^\]]*)\]~s', $pdf, $kids);

        if (! isset($kids[1])) {
            throw new \RuntimeException('The PDF carries no page tree: the text cannot be read back.');
        }

        preg_match_all('~(\d+)\s+0\s+R~', $kids[1], $pageIds);

        $offsets = self::objectOffsets($pdf);
        $contents = [];

        foreach (array_unique($pageIds[1]) as $pageId) {
            $page = self::object($pdf, $offsets, (int) $pageId);
            preg_match_all('~/Contents\s+(\d+)\s+0\s+R~', $page, $streamIds);

            $content = '';

            foreach ($streamIds[1] as $streamId) {
                $stream = self::object($pdf, $offsets, (int) $streamId);

                if (preg_match('~stream\r?\n(.*?)\r?\nendstream~s', $stream, $match) !== 1) {
                    continue;
                }

                $content .= str_contains($stream, 'FlateDecode')
                    ? (@gzuncompress($match[1]) ?: '')
                    : $match[1];
            }

            $contents[] = $content;
        }

        return $contents;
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

    /**
     * The text runs of a content stream, regrouped by vertical position:
     * runs sharing a baseline (the cells of a table row) form one line. A
     * space is inserted between two runs only when neither carries it.
     *
     * @return list<string>
     */
    private static function lines(string $content): array
    {
        preg_match_all(
            '~(-?[\d.]+)\s+(-?[\d.]+)\s+Td(?:\s*/[A-Za-z0-9]+\s+[\d.]+\s+Tf)?\s*(?:\[(.*?)\]\s*TJ|\(((?:\\\\.|[^\\\\)])*)\)\s*Tj)~s',
            $content,
            $runs,
            PREG_SET_ORDER,
        );

        $lines = [];

        foreach ($runs as $run) {
            $text = $run[3] !== '' ? self::arrayText($run[3]) : self::decode($run[4] ?? '');

            if ($text === '') {
                continue;
            }

            $position = (string) round((float) $run[2]);

            if (! isset($lines[$position])) {
                $lines[$position] = $text;
            } elseif (self::closesPreviousRun($text)) {
                $lines[$position] .= $text;
            } elseif (! str_ends_with($lines[$position], ' ') && ! str_starts_with($text, ' ')) {
                $lines[$position] .= ' '.$text;
            } else {
                $lines[$position] .= $text;
            }
        }

        return array_values($lines);
    }

    /**
     * Whether a run opens with closing punctuation: it then closes the
     * previous run (", du" right after a styled word) instead of standing
     * apart like the next cell of a table row.
     */
    private static function closesPreviousRun(string $text): bool
    {
        return preg_match('~^[,.;:!?)]~', $text) === 1;
    }

    /**
     * The text of a `TJ` run: its literal strings, concatenated.
     */
    private static function arrayText(string $array): string
    {
        preg_match_all('~\(((?:\\\\.|[^\\\\)])*)\)~s', $array, $strings);

        return implode('', array_map(self::decode(...), $strings[1]));
    }

    /**
     * A literal PDF string as text: escapes are resolved byte by byte, then
     * every pair of bytes — one glyph, its Unicode code point in big endian
     * — becomes a character.
     */
    private static function decode(string $bytes): string
    {
        $raw = '';
        $length = strlen($bytes);

        for ($i = 0; $i < $length; $i++) {
            $byte = $bytes[$i];

            if ($byte !== '\\' || $i + 1 >= $length) {
                $raw .= $byte;

                continue;
            }

            $next = $bytes[$i + 1];

            if (ctype_digit($next)) {
                $octal = $next;
                $i++;

                while ($i + 1 < $length && strlen($octal) < 3 && ctype_digit($bytes[$i + 1])) {
                    $octal .= $bytes[++$i];
                }

                $raw .= chr((int) octdec($octal));

                continue;
            }

            $raw .= match ($next) {
                'n' => "\n",
                'r' => "\r",
                't' => "\t",
                'b' => "\x08",
                'f' => "\x0c",
                'v' => "\x0b",
                default => $next,
            };
            $i++;
        }

        $text = '';

        for ($i = 0; $i + 1 < strlen($raw); $i += 2) {
            $text .= mb_chr((ord($raw[$i]) << 8) | ord($raw[$i + 1]), 'UTF-8');
        }

        return $text;
    }
}
