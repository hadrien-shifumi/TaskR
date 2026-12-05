<?php

namespace Tests\Unit;

use App\Support\PdfRenderer;
use Dompdf\Dompdf;
use RuntimeException;
use Tests\Support\PdfText;
use Tests\TestCase;

/**
 * The contract with the PDF engine. The engine runs on user-written HTML:
 * every option that could let it read a file, reach the network or run
 * code is locked here, and the two behaviours the export builds upon —
 * the sheet where a block starts, the text read back from the file — are
 * pinned so an engine upgrade cannot silently drop them.
 */
class PdfRendererTest extends TestCase
{
    private const BASE_CSS = '@page { size: A4; margin: 20mm; } body { font-family: "DejaVu Sans", sans-serif; font-size: 10pt; }';

    private static function document(string $body, string $css = ''): string
    {
        return '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8"><style>'
            .self::BASE_CSS.$css
            .'</style></head><body>'.$body.'</body></html>';
    }

    public function test_creates_a_fresh_engine_per_call(): void
    {
        $renderer = new PdfRenderer;

        // The engine is never shared between two renderings: under a worker
        // server the process lives long, and nothing may carry over.
        $this->assertNotSame($renderer->createEngine(), $renderer->createEngine());
    }

    public function test_locks_the_engine_options(): void
    {
        $options = (new PdfRenderer)->createEngine()->getOptions();

        // No PHP, no JavaScript, no remote resource: the HTML comes from
        // page authors.
        $this->assertFalse($options->getIsPhpEnabled());
        $this->assertFalse($options->getIsJavascriptEnabled());
        $this->assertFalse($options->getIsRemoteEnabled());

        // The only loadable protocol carries the engine's own bundled fonts
        // and default stylesheet; no other local path is readable (the
        // engine always allows its own directory on top of this list).
        $this->assertSame(['file://'], array_keys($options->getAllowedProtocols()));
        $this->assertSame([], $options->getChroot());

        // A4 portrait, on a font that covers the French text.
        $this->assertSame('a4', $options->getDefaultPaperSize());
        $this->assertSame('portrait', $options->getDefaultPaperOrientation());
        $this->assertSame('dejavu sans', $options->getDefaultFont());
    }

    public function test_renders_a_single_sheet_a4_pdf(): void
    {
        $result = (new PdfRenderer)->render(self::document('<p>Bonjour</p>'));

        $this->assertStringStartsWith('%PDF', $result->pdf);
        $this->assertSame(1, $result->pageCount);
        $this->assertSame(1, PdfText::sheetCount($result->pdf));
        $this->assertMatchesRegularExpression('~/MediaBox \[0\.000 0\.000 59[58]\.\d+ 84[12]\.\d+\]~', $result->pdf, 'The sheets are A4 (595.28 × 841.89 pt).');
        $this->assertSame([], $result->anchorPages);
        $this->assertSame(['Bonjour'], PdfText::sheets($result->pdf));
    }

    public function test_reports_the_sheet_where_each_anchored_block_starts(): void
    {
        $body = '<p>Introduction</p>'
            .'<section id="page-alpha">Alpha</section>'
            .'<section id="page-beta">Beta<ul><li><span id="page-nested">imbriqué</span></li></ul></section>'
            .'<section id="annexe">Annexe</section>';
        $css = 'section { page-break-before: always; }';

        $result = (new PdfRenderer)->render(self::document($body, $css), 'page-');

        // Only the ids carrying the prefix are reported, by sheet number —
        // the same number the page counter prints in a footer.
        $this->assertSame(['page-alpha' => 2, 'page-beta' => 3, 'page-nested' => 3], $result->anchorPages);
        $this->assertSame(4, $result->pageCount);
        $this->assertSame(['Introduction', 'Alpha', "Beta\nimbriqué", 'Annexe'], PdfText::sheets($result->pdf));
    }

    public function test_never_loads_an_image_nor_runs_a_script(): void
    {
        $body = '<p>Avant</p>'
            .'<img src="https://assets.invalid/pixel.png" alt="pix">'
            .'<img src="file:///etc/passwd" alt="pass">'
            .'<script type="text/php">echo "PHP EXECUTÉ";</script>'
            .'<script>app.alert("JS");</script>'
            .'<p>Après</p>';

        $result = (new PdfRenderer)->render(self::document($body));

        $this->assertStringNotContainsString('/Subtype /Image', $result->pdf);
        $this->assertStringNotContainsString('/JavaScript', $result->pdf);

        // An image the engine may not load is replaced by its alternative
        // text; the scripts leave no trace.
        $this->assertSame("Avant\npix pass\nAprès", PdfText::sheets($result->pdf)[0]);
    }

    public function test_raises_no_deprecation_notice(): void
    {
        $deprecations = [];

        set_error_handler(function (int $level, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, E_DEPRECATED | E_USER_DEPRECATED);

        try {
            (new PdfRenderer)->render(self::document('<p>Éléments ☑ ☐</p><table><tr><td>cellule</td></tr></table><pre><code>$a = 1;</code></pre>'));
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $deprecations);
    }

    public function test_leaves_the_php_settings_untouched_after_a_rendering(): void
    {
        $encoding = mb_internal_encoding();
        $locale = setlocale(LC_NUMERIC, '0');

        (new PdfRenderer)->render(self::document('<p>Bonjour</p>'));

        $this->assertSame($encoding, mb_internal_encoding());
        $this->assertSame($locale, setlocale(LC_NUMERIC, '0'));
    }

    public function test_restores_the_php_settings_even_when_the_rendering_fails(): void
    {
        $renderer = new class extends PdfRenderer
        {
            public function createEngine(): Dompdf
            {
                return new class extends Dompdf
                {
                    public function render(): void
                    {
                        // What the real engine does before laying out: it
                        // rewrites three PHP settings, and restores them
                        // only when the rendering completes.
                        mb_internal_encoding('ISO-8859-1');
                        ini_set('pcre.jit', '0');
                        setlocale(LC_NUMERIC, 'C');

                        throw new RuntimeException('layout failure');
                    }
                };
            }
        };

        $encoding = mb_internal_encoding();
        $pcreJit = ini_get('pcre.jit');
        $locale = setlocale(LC_NUMERIC, '0');

        try {
            $renderer->render(self::document('<p>Bonjour</p>'));
            $this->fail('The failure of the engine must surface.');
        } catch (RuntimeException $exception) {
            $this->assertSame('layout failure', $exception->getMessage());
        }

        // A worker server keeps the process: nothing of the failed
        // rendering may leak into the next request.
        $this->assertSame($encoding, mb_internal_encoding());
        $this->assertSame($pcreJit, ini_get('pcre.jit'));
        $this->assertSame($locale, setlocale(LC_NUMERIC, '0'));
    }
}
