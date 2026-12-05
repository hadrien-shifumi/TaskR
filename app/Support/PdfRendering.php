<?php

namespace App\Support;

/**
 * The outcome of one HTML → PDF rendering.
 */
final class PdfRendering
{
    /**
     * @param  array<string, int>  $anchorPages  Sheet where each reported anchored block begins, keyed by its `id`.
     */
    public function __construct(
        public readonly string $pdf,
        public readonly int $pageCount,
        public readonly array $anchorPages,
    ) {}
}
