<?php

namespace Tests\Unit;

use App\Support\SafeMarkdown;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Markdown → HTML step of the PDF export. The HTML it produces is fed
 * to the PDF engine, never to a browser: it must carry every formatting the
 * editor can write, and nothing a page author could use to make the server
 * read a file, call out to the network, or emit active content.
 */
class SafeMarkdownTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The placeholders of an image are server-side texts: pin the
        // locale instead of depending on the application default.
        $this->app->setLocale('fr');
    }

    public function test_renders_the_common_mark_blocks_the_editor_can_produce(): void
    {
        $markdown = <<<'MD'
        # Titre

        Un paragraphe avec du **gras**, de *l'italique*, du `code en ligne` et ~~du barré~~.

        > Une citation.
        >
        > Elle a deux paragraphes.

        ---

        1. Premier
        2. Deuxième
           - Puce imbriquée

        ```php
        echo "bonjour";
        ```

        Terminé.
        MD;

        $html = SafeMarkdown::toHtml($markdown);

        $this->assertStringContainsString('<h2>Titre</h2>', $html);
        $this->assertStringContainsString('<strong>gras</strong>', $html);
        $this->assertStringContainsString('<em>l\'italique</em>', $html);
        $this->assertStringContainsString('<code>code en ligne</code>', $html);
        $this->assertStringContainsString('<del>du barré</del>', $html);
        $this->assertStringContainsString('<blockquote>', $html);
        $this->assertStringContainsString('<hr />', $html);
        $this->assertStringContainsString('<ol>', $html);
        $this->assertStringContainsString('<li>Premier</li>', $html);
        $this->assertStringContainsString('<ul>', $html);
        $this->assertStringContainsString('<li>Puce imbriquée</li>', $html);
        $this->assertStringContainsString('<pre><code class="language-php">echo &quot;bonjour&quot;;', $html);
        $this->assertStringContainsString('<p>Terminé.</p>', $html);
    }

    public function test_keeps_the_french_accents_and_typography(): void
    {
        $html = SafeMarkdown::toHtml('Élément à l\'état « brut » : l\'œuvre — déjà vu…');

        $this->assertStringContainsString('Élément à l\'état « brut » : l\'œuvre — déjà vu…', $html);
    }

    public function test_shifts_the_content_headings_one_level_below_the_page_title(): void
    {
        $html = SafeMarkdown::toHtml("# Un\n\n## Deux\n\n### Trois\n\n#### Quatre\n\n##### Cinq\n\n###### Six");

        // The page title is the document's only level-one heading: the body's
        // own headings start one level lower, and never beyond level six.
        $this->assertStringContainsString('<h2>Un</h2>', $html);
        $this->assertStringContainsString('<h3>Deux</h3>', $html);
        $this->assertStringContainsString('<h4>Trois</h4>', $html);
        $this->assertStringContainsString('<h5>Quatre</h5>', $html);
        $this->assertStringContainsString('<h6>Cinq</h6>', $html);
        $this->assertStringContainsString('<h6>Six</h6>', $html);
        $this->assertStringNotContainsString('<h1>', $html);
        $this->assertStringNotContainsString('<h7>', $html);
    }

    public function test_drops_a_leading_heading_that_repeats_the_page_title(): void
    {
        // Case, surrounding spaces and inline formatting do not matter: the
        // heading is still the page title written a second time.
        $html = SafeMarkdown::toHtml("#   **Glossaire** produit\n\nLe vocabulaire du projet.", 'glossaire PRODUIT');

        $this->assertStringNotContainsString('Glossaire', $html);
        $this->assertStringContainsString('<p>Le vocabulaire du projet.</p>', $html);
    }

    public function test_keeps_a_leading_heading_that_differs_from_the_page_title(): void
    {
        $html = SafeMarkdown::toHtml("# Vocabulaire\n\nLe texte.", 'Glossaire produit');

        $this->assertStringContainsString('<h2>Vocabulaire</h2>', $html);
    }

    public function test_keeps_a_repeated_heading_when_it_is_not_the_first_block(): void
    {
        $html = SafeMarkdown::toHtml("Introduction.\n\n# Glossaire produit\n\nLe texte.", 'Glossaire produit');

        // Only a heading that opens the body is a repetition of the title.
        $this->assertStringContainsString('<h2>Glossaire produit</h2>', $html);
    }

    public function test_keeps_the_leading_heading_when_no_page_title_is_given(): void
    {
        $html = SafeMarkdown::toHtml('# Glossaire produit');

        $this->assertStringContainsString('<h2>Glossaire produit</h2>', $html);
    }

    public function test_neutralizes_raw_html(): void
    {
        $markdown = <<<'MD'
        <script>alert('xss')</script>

        Un mot en <b onclick="alert(1)">gras forcé</b> dans la phrase.

        <div style="background: url(https://evil.example/x.png)">Un bloc</div>

        <img src="https://evil.example/pixel.png" onerror="alert(1)">
        MD;

        $html = SafeMarkdown::toHtml($markdown);

        // Nothing of the markup reaches the output as markup: the tags are
        // shown as literal text, exactly as the page renderer displays them.
        // (Quotes stay readable inside that text: they are inert once the
        // tag around them is escaped.)
        foreach (['<script', '<b ', '<div', '<img'] as $needle) {
            $this->assertStringNotContainsString($needle, $html, "Raw HTML must never reach the output as markup: {$needle}.");
        }

        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('&lt;b onclick=', $html);
        $this->assertStringContainsString('gras forcé', $html);
        $this->assertStringContainsString('&lt;div', $html);
        $this->assertStringContainsString('&lt;img', $html);
    }

    public function test_renders_a_body_the_parser_rejects_as_literal_text(): void
    {
        // A body that is not valid UTF-8 cannot be parsed as Markdown: the
        // export must not fail on that page, its raw text is shown instead.
        $html = SafeMarkdown::toHtml("Titre \xC3\x28 fin", 'Titre');

        $this->assertStringStartsWith('<pre class="md-unparsed">', $html);
        $this->assertStringContainsString('Titre ', $html);
        $this->assertStringContainsString(' fin</pre>', $html);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unsafeLinkProvider(): array
    {
        return [
            'javascript scheme' => ['javascript:alert(1)'],
            'javascript scheme with a tab' => ["java\tscript:alert(1)"],
            'javascript scheme, uppercase' => ['JavaScript:alert(1)'],
            'vbscript scheme' => ['vbscript:msgbox(1)'],
            'data URI' => ['data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg=='],
            'file scheme' => ['file:///etc/passwd'],
            'ftp scheme' => ['ftp://evil.example/x'],
            'protocol relative' => ['//evil.example/x'],
            'path relative' => ['../secret'],
            'bare relative' => ['secret.pdf'],
        ];
    }

    #[DataProvider('unsafeLinkProvider')]
    public function test_renders_an_unsafe_link_as_plain_text(string $url): void
    {
        $html = SafeMarkdown::toHtml("[le piège]({$url})");

        // The link text survives, the target never becomes a link. (A target
        // Markdown refuses to parse as a link stays visible as inert text.)
        $this->assertStringNotContainsString('<a ', $html);
        $this->assertStringNotContainsString('href=', $html);
        $this->assertStringContainsString('le piège', $html);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function safeLinkProvider(): array
    {
        return [
            'https' => ['https://example.com/doc', 'https://example.com/doc'],
            'http' => ['http://example.com', 'http://example.com'],
            'mailto' => ['mailto:camille@example.com', 'mailto:camille@example.com'],
            'root relative' => ['/knowledge/01HXYPAGE0000000000000000', '/knowledge/01HXYPAGE0000000000000000'],
            'fragment' => ['#sommaire', '#sommaire'],
            'https, uppercase scheme' => ['HTTPS://example.com/doc', 'HTTPS://example.com/doc'],
        ];
    }

    #[DataProvider('safeLinkProvider')]
    public function test_keeps_the_links_the_page_renderer_allows(string $url, string $expectedHref): void
    {
        $html = SafeMarkdown::toHtml("[la doc]({$url} \"Un titre\")");

        $this->assertStringContainsString('<a href="'.$expectedHref.'" title="Un titre">la doc</a>', $html);
    }

    public function test_links_the_bare_urls_and_mail_addresses(): void
    {
        $html = SafeMarkdown::toHtml('Voir https://example.com/accueil et écrire à camille@example.com.');

        $this->assertStringContainsString('<a href="https://example.com/accueil">', $html);
        $this->assertStringContainsString('<a href="mailto:camille@example.com">', $html);
    }

    public function test_escapes_the_characters_that_could_break_out_of_a_link(): void
    {
        // Quotes and spaces in a target are percent-encoded or escaped:
        // none of them can close the href attribute early.
        $html = SafeMarkdown::toHtml('[le piège](<https://example.com/?a=1&b="2" onclick=\'x\'>)');

        $this->assertStringContainsString('href="https://example.com/?a=1&amp;b=%222%22%20onclick=&#039;x&#039;">le piège</a>', $html);
        $this->assertStringNotContainsString('onclick=\'x\'>', $html);
    }

    public function test_replaces_a_remote_image_by_its_alt_text_and_address(): void
    {
        $html = SafeMarkdown::toHtml('![Logo produit & partenaire](https://cdn.example.com/logo.png)');

        $this->assertStringContainsString('[Image non reprise : Logo produit &amp; partenaire (https://cdn.example.com/logo.png)]', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('src=', $html);
    }

    public function test_replaces_an_unlabeled_remote_image_by_its_address(): void
    {
        $html = SafeMarkdown::toHtml('![](https://cdn.example.com/logo.png)');

        $this->assertStringContainsString('[Image non reprise : https://cdn.example.com/logo.png]', $html);
        $this->assertStringNotContainsString('<img', $html);
    }

    public function test_replaces_a_local_image_by_its_alt_text_only(): void
    {
        // A storage path means nothing to the reader of a printed document:
        // only the description is carried over, never a server path.
        $html = SafeMarkdown::toHtml('![Schéma de déploiement](/storage/knowledge/schema.png)');

        $this->assertStringContainsString('[Image non reprise : Schéma de déploiement]', $html);
        $this->assertStringNotContainsString('/storage/', $html);
        $this->assertStringNotContainsString('<img', $html);
    }

    public function test_replaces_an_image_without_description_by_a_bare_mention(): void
    {
        $html = SafeMarkdown::toHtml('![](/storage/knowledge/schema.png)');

        $this->assertStringContainsString('[Image non reprise]', $html);
    }

    public function test_translates_the_image_placeholder(): void
    {
        $this->app->setLocale('en');

        $html = SafeMarkdown::toHtml('![Schema](https://cdn.example.com/schema.png)');

        $this->assertStringContainsString('[Image not included: Schema (https://cdn.example.com/schema.png)]', $html);
    }

    public function test_renders_task_lists_with_printable_symbols(): void
    {
        $html = SafeMarkdown::toHtml("- [ ] À faire\n- [x] Fait\n- [X] Fait aussi");

        // A form checkbox does not print: the state becomes a symbol the
        // embedded font carries, and the list loses its bullets.
        $this->assertStringContainsString('<ul class="task-list">', $html);
        $this->assertStringContainsString('<span class="task-marker">☐</span> À faire', $html);
        $this->assertStringContainsString('<span class="task-marker">☑</span> Fait</li>', $html);
        $this->assertStringContainsString('<span class="task-marker">☑</span> Fait aussi', $html);
        $this->assertStringNotContainsString('<input', $html);
    }

    public function test_keeps_the_bullets_of_an_ordinary_list(): void
    {
        $html = SafeMarkdown::toHtml('- [préparé] Premier\n- Deuxième');

        // A bracketed word is not a task marker: the list stays a plain one.
        $this->assertStringContainsString('<ul>', $html);
        $this->assertStringNotContainsString('task-list', $html);
        $this->assertStringNotContainsString('task-marker', $html);
    }

    public function test_renders_tables_with_their_alignment(): void
    {
        $markdown = <<<'MD'
        | Ref | Montant | Validé |
        | :--- | ---: | :---: |
        | A1 | 1 200,50 € | oui |
        | **B2** | `_x_` | non |
        MD;

        $html = SafeMarkdown::toHtml($markdown);

        $this->assertStringContainsString('<table>', $html);
        $this->assertStringContainsString('<thead>', $html);
        $this->assertStringContainsString('<th align="left">Ref</th>', $html);
        $this->assertStringContainsString('<th align="right">Montant</th>', $html);
        $this->assertStringContainsString('<th align="center">Validé</th>', $html);
        $this->assertStringContainsString('<td align="left">A1</td>', $html);
        $this->assertStringContainsString('<td align="right">1 200,50 €</td>', $html);
        $this->assertStringContainsString('<td align="left"><strong>B2</strong></td>', $html);
        $this->assertStringContainsString('<td align="right"><code>_x_</code></td>', $html);
    }

    public function test_safe_markdown_renders_taskr_references_as_bold_text_without_broken_links(): void
    {
        $markdown = <<<'MD'
        Voir [@camille](taskr://user/camille), [@Site vitrine](taskr://project/site-vitrine), [#Page de profil](taskr://issue/01ARZ3NDEKTSV4RRFFQ69G5FAV) et [_Page_v1_final](taskr://knowledge/01ARZ3NDEKTSV4RRFFQ69G5FAV).
        MD;

        $html = SafeMarkdown::toHtml($markdown);

        // A reference is bold text: the label survives verbatim (including
        // its underscores) and no link or emphasis markup leaks out.
        $this->assertStringContainsString('<strong class="md-reference">@camille</strong>', $html);
        $this->assertStringContainsString('<strong class="md-reference">@Site vitrine</strong>', $html);
        $this->assertStringContainsString('<strong class="md-reference">#Page de profil</strong>', $html);
        $this->assertStringContainsString('<strong class="md-reference">_Page_v1_final</strong>', $html);
        $this->assertStringNotContainsString('<a ', $html);
        $this->assertStringNotContainsString('href=', $html);
        $this->assertStringNotContainsString('<em>', $html);

        // Ordinary underscore emphasis outside a reference stays untouched.
        $this->assertStringContainsString('<em>italique</em>', SafeMarkdown::toHtml('Un mot en _italique_.'));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function malformedTaskrReferenceProvider(): array
    {
        return [
            'unknown type' => ['[le piège](taskr://evil/foo)', 'le piège'],
            'malformed issue id' => ['[le ticket](taskr://issue/invalid)', 'le ticket'],
            'malformed knowledge id' => ['[la page](taskr://knowledge/short)', 'la page'],
            'malformed user handle' => ['[le compte](taskr://user/UPPER!handle)', 'le compte'],
            'missing id' => ['[la page](taskr://knowledge/)', 'la page'],
        ];
    }

    #[DataProvider('malformedTaskrReferenceProvider')]
    public function test_neutralizes_a_malformed_taskr_reference_as_plain_text(string $markdown, string $label): void
    {
        $html = SafeMarkdown::toHtml($markdown);

        // The label survives as plain text: no link, no reference styling.
        $this->assertStringNotContainsString('<a ', $html);
        $this->assertStringNotContainsString('href=', $html);
        $this->assertStringNotContainsString('md-reference', $html);
        $this->assertStringContainsString($label, $html);
    }

    public function test_returns_an_empty_string_for_an_empty_body(): void
    {
        $this->assertSame('', SafeMarkdown::toHtml(''));
        $this->assertSame('', SafeMarkdown::toHtml("\n\n  \n"));
    }

    public function test_returns_a_trimmed_document(): void
    {
        $this->assertSame('<p>Un seul paragraphe.</p>', SafeMarkdown::toHtml("\n\nUn seul paragraphe.\n\n"));
    }
}
