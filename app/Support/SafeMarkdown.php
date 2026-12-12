<?php

namespace App\Support;

use InvalidArgumentException;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Exception\CommonMarkException;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Extension\TaskList\TaskListItemMarker;
use League\CommonMark\Node\Node;
use League\CommonMark\Node\StringContainerHelper;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\HtmlRenderer;
use League\CommonMark\Renderer\NodeRendererInterface;

/**
 * Markdown → HTML for a document that leaves the application.
 *
 * The output feeds the PDF engine, and the page bodies are written by
 * users: the HTML must carry every formatting the editor can write, and
 * nothing a page author could use to make the server read a file, call out
 * to the network, or emit active content. Hence:
 *
 * - raw HTML is escaped and shown as literal text, like the page renderer;
 * - a link keeps its target only with the schemes the page renderer allows;
 * - an image is never loaded: it becomes a readable text placeholder;
 * - a task-list checkbox becomes a symbol, since a form control does not
 *   print;
 * - the body's headings start one level below the page title, and a heading
 *   that opens the body by repeating the page title is dropped.
 */
class SafeMarkdown
{
    public const TASK_CHECKED = '☑';

    public const TASK_UNCHECKED = '☐';

    /**
     * Render a page body as safe HTML. An empty body renders as an empty
     * string. A body the parser cannot handle is rendered as its literal
     * text instead of failing the whole export.
     */
    public static function toHtml(string $markdown, ?string $pageTitle = null): string
    {
        $markdown = trim($markdown);

        if ($markdown === '') {
            return '';
        }

        try {
            return trim(self::render($markdown, $pageTitle));
        } catch (CommonMarkException) {
            return '<pre class="md-unparsed">'.e($markdown).'</pre>';
        }
    }

    private static function render(string $markdown, ?string $pageTitle): string
    {
        $environment = new Environment([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
        ]);

        $environment->addExtension(new CommonMarkCoreExtension);
        $environment->addExtension(new GithubFlavoredMarkdownExtension);

        $environment->addRenderer(Heading::class, self::renderer(self::renderHeading(...)), 10);
        $environment->addRenderer(Link::class, self::renderer(self::renderLink(...)), 10);
        $environment->addRenderer(Image::class, self::renderer(self::renderImage(...)), 10);
        $environment->addRenderer(TaskListItemMarker::class, self::renderer(self::renderTaskMarker(...)), 10);

        $document = (new MarkdownParser($environment))->parse(self::neutralizeReferenceLabels($markdown));

        self::dropRepeatedTitle($document->firstChild(), $pageTitle);
        self::markTaskLists($document);

        return (new HtmlRenderer($environment))->renderDocument($document);
    }

    /**
     * A node renderer delegating to one of the render methods below: the
     * method keeps the outer class' scope, the engine only needs the
     * interface.
     *
     * @param  \Closure(Node, ChildNodeRendererInterface): (string|\Stringable)  $render
     */
    private static function renderer(\Closure $render): NodeRendererInterface
    {
        return new class($render) implements NodeRendererInterface
        {
            /**
             * @param  \Closure(Node, ChildNodeRendererInterface): (string|\Stringable)  $render
             */
            public function __construct(private readonly \Closure $render) {}

            public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
            {
                return (string) ($this->render)($node, $childRenderer);
            }
        };
    }

    private static function renderHeading(Node $node, ChildNodeRendererInterface $children): string
    {
        if (! $node instanceof Heading) {
            throw new InvalidArgumentException('The heading renderer only renders heading nodes.');
        }

        $tag = 'h'.min($node->getLevel() + 1, 6);

        return "<{$tag}>{$children->renderNodes($node->children())}</{$tag}>";
    }

    /**
     * A taskr:// reference is bold text, never a link: the label survives
     * verbatim (an invalid target falls through to the plain-text branch
     * below, like any other unsafe URL).
     */
    private static function renderLink(Node $node, ChildNodeRendererInterface $children): string
    {
        if (! $node instanceof Link) {
            throw new InvalidArgumentException('The link renderer only renders link nodes.');
        }

        if (TaskrReference::parseUri($node->getUrl()) !== null) {
            return '<strong class="md-reference">'.(string) $children->renderNodes($node->children()).'</strong>';
        }

        $text = (string) $children->renderNodes($node->children());
        $url = self::safeUrl($node->getUrl());

        if ($url === null) {
            return $text;
        }

        $title = $node->getTitle() !== null ? ' title="'.e($node->getTitle()).'"' : '';

        return '<a href="'.e($url).'"'.$title.'>'.$text.'</a>';
    }

    /**
     * An image is never loaded — the engine would have to reach out to the
     * network or read a server file. Its description (or its address when
     * it has none, or lives on the web) is carried as a visible mention.
     */
    private static function renderImage(Node $node, ChildNodeRendererInterface $children): string
    {
        if (! $node instanceof Image) {
            throw new InvalidArgumentException('The image renderer only renders image nodes.');
        }

        $address = $node->getUrl();
        $remoteAddress = preg_match('~^https?://~i', $address) === 1 ? $address : null;
        $subject = trim(StringContainerHelper::getChildText($node));

        if ($subject === '') {
            $subject = $remoteAddress ?? '';
        } elseif ($remoteAddress !== null) {
            $subject .= ' ('.$remoteAddress.')';
        }

        $label = $subject === ''
            ? __('knowledge_export.image')
            : __('knowledge_export.image_of', ['subject' => $subject]);

        return '<span class="md-image">['.e($label).']</span>';
    }

    private static function renderTaskMarker(Node $node, ChildNodeRendererInterface $children): string
    {
        if (! $node instanceof TaskListItemMarker) {
            throw new InvalidArgumentException('The task renderer only renders task marker nodes.');
        }

        return '<span class="task-marker">'.($node->isChecked() ? self::TASK_CHECKED : self::TASK_UNCHECKED).'</span>';
    }

    /**
     * The label of a taskr:// reference is displayed literally, like the
     * page renderer shows it: the emphasis markers inside a title (e.g.
     * `[_Page_v1_final](…)`) are escaped before parsing so CommonMark never
     * turns them into markup the plain-text label would lose. Labels of
     * ordinary links are left untouched.
     */
    private static function neutralizeReferenceLabels(string $markdown): string
    {
        return (string) preg_replace_callback(
            '/\[((?:\\\]|[^\]])*)\]\((taskr:\/\/(?:user|project|issue|knowledge)\/[^)\s]+)\)/i',
            fn (array $match): string => '['.str_replace(
                ['_', '*', '~'],
                ['\_', '\*', '\~'],
                $match[1],
            ).']('.$match[2].')',
            $markdown,
        );
    }

    /**
     * Same filter as the page renderer (safeUrl): http(s) and mailto
     * documents, root-relative paths and fragments. Everything else —
     * other schemes, protocol-relative and plain relative paths — is
     * neutralized.
     */
    private static function safeUrl(string $url): ?string
    {
        $url = trim($url);

        if (preg_match('~^(https?://|mailto:)~i', $url) === 1) {
            return $url;
        }

        if (preg_match('~^/[^/]~', $url) === 1 || str_starts_with($url, '#')) {
            return $url;
        }

        return null;
    }

    /**
     * A page body often opens with the page title as its own heading: the
     * document already carries the title right above, the repeat is
     * dropped. Only the very first block qualifies.
     */
    private static function dropRepeatedTitle(?Node $firstBlock, ?string $pageTitle): void
    {
        if ($pageTitle === null || ! $firstBlock instanceof Heading) {
            return;
        }

        if (self::normalizeTitle($pageTitle) === self::normalizeTitle(StringContainerHelper::getChildText($firstBlock))) {
            $firstBlock->detach();
        }
    }

    private static function normalizeTitle(string $text): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text) ?? $text), 'UTF-8');
    }

    /**
     * Flag the lists holding a task marker so the stylesheet can drop
     * their bullets: the marker already opens each line.
     */
    private static function markTaskLists(Node $document): void
    {
        foreach ($document->iterator() as $node) {
            if (! $node instanceof ListBlock) {
                continue;
            }

            foreach ($node->iterator() as $descendant) {
                if ($descendant instanceof TaskListItemMarker) {
                    $node->data->set('attributes/class', 'task-list');

                    break;
                }
            }
        }
    }
}
