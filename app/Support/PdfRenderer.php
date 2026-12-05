<?php

namespace App\Support;

use DOMElement;
use Dompdf\Canvas;
use Dompdf\Dompdf;
use Dompdf\Frame;
use Dompdf\Options;

/**
 * HTML → PDF, one engine per rendering.
 *
 * The engine runs on HTML partly written by page authors, so its options
 * are locked here: no PHP, no JavaScript, no remote resource, no local
 * file beyond the engine's own directory (its bundled fonts and default
 * stylesheet), A4 portrait on an embedded font that covers the French
 * text. Nothing is kept between two renderings — no shared engine, no
 * static state: under a worker server the process lives long.
 */
class PdfRenderer
{
    /**
     * A fresh engine with the locked options. Public so the options can be
     * asserted on, and so a failing engine can be substituted in a test.
     */
    public function createEngine(): Dompdf
    {
        $options = new Options;

        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setIsRemoteEnabled(false);

        // The only loadable protocol carries the engine's own resources;
        // the chroot adds nothing to it (the engine always allows its own
        // directory on top of this list).
        $options->setAllowedProtocols(['file://']);
        $options->setChroot([]);

        $options->setDefaultPaperSize('a4');
        $options->setDefaultPaperOrientation('portrait');
        $options->setDefaultFont('dejavu sans');
        $options->setIsFontSubsettingEnabled(true);

        return new Dompdf($options);
    }

    /**
     * Render an HTML document.
     *
     * @param  string  $anchorPrefix  Reports, for every element whose `id` starts with it, the sheet where that element begins — the same number the page counter prints in a footer.
     */
    public function render(string $html, string $anchorPrefix = ''): PdfRendering
    {
        $encoding = mb_internal_encoding();
        $pcreJit = ini_get('pcre.jit');
        $locale = setlocale(LC_NUMERIC, '0');

        try {
            return $this->renderWith($this->createEngine(), $html, $anchorPrefix);
        } finally {
            // The engine rewrites three PHP settings before laying out and
            // restores them only on success: a failed rendering must not
            // leak them into the next request of a long-lived worker.
            mb_internal_encoding($encoding);

            if (is_string($pcreJit)) {
                ini_set('pcre.jit', $pcreJit);
            }

            if (is_string($locale)) {
                setlocale(LC_NUMERIC, $locale);
            }

            // The engine is out of scope by now, but the frame tree it
            // built is heavily cross-referenced: it is collected right
            // away, not at the next cycle collection — a document rendered
            // twice in a row then peaks at one tree, not two.
            gc_collect_cycles();
        }
    }

    private function renderWith(Dompdf $dompdf, string $html, string $anchorPrefix): PdfRendering
    {
        $anchorPages = [];

        $dompdf->setCallbacks([
            [
                'event' => 'begin_frame',
                'f' => function (Frame $frame, Canvas $canvas) use (&$anchorPages, $anchorPrefix): void {
                    $node = $frame->get_node();
                    $id = $node instanceof DOMElement ? $node->getAttribute('id') : '';

                    if ($anchorPrefix !== '' && str_starts_with($id, $anchorPrefix) && ! array_key_exists($id, $anchorPages)) {
                        $anchorPages[$id] = $canvas->get_page_number();
                    }
                },
            ],
        ]);

        // The document is always a UTF-8 string: say it, so the text
        // never depends on a charset declared in the HTML itself.
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->render();

        return new PdfRendering($dompdf->output(), (int) $dompdf->getCanvas()->get_page_count(), $anchorPages);
    }
}
