<?php

declare(strict_types=1);

namespace Blocc\Views;

use Blocc\Core\Slug;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\ExternalLink\ExternalLinkExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Extension\HeadingPermalink\HeadingPermalinkExtension;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Normalizer\TextNormalizerInterface;
use Phiki\Adapters\CommonMark\PhikiExtension;
use Phiki\Theme\Theme;

/** CommonMark (GFM) mit Sicherheits-Defaults laut Doku (security.md) und Phiki-Codeblöcken in Hell/Dunkel. */
final class Markdown
{
    /** IDs, die Theme und Kommentare selbst vergeben: Eine Überschrift „Comments“ bekommt comments-1. */
    private const RESERVED = [
        'author-title', 'autor', 'autor-name', 'comment-email', 'comment-hint', 'comment-name', 'comment-text', 'comment-website', 'comments', 'comments-title',
        'kommentar-gesendet', 'main', 'q', 'related-title', 'sidebar', 'site-nav', 'toc-title', 'top',
    ];

    private readonly MarkdownConverter $converter;

    public function __construct(string $internalHost)
    {
        $environment = new Environment([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 50,
            'slug_normalizer' => ['reserved' => self::RESERVED, 'instance' => new class implements TextNormalizerInterface {
                public function normalize(string $text, array $context = []): string
                {
                    $slug = Slug::make($text);

                    return $slug === '' ? 'abschnitt' : $slug;
                }
            }],
            // IDs direkt an der Überschrift, ohne Permalink-Anker (weniger Rauschen für Screenreader).
            'heading_permalink' => ['insert' => 'none', 'apply_id_to_heading' => true, 'id_prefix' => '', 'fragment_prefix' => ''],
            // Breite Tabellen scrollen in ihrem Kasten, auch per Tastatur (WCAG 1.4.10, 2.1.1).
            'table' => ['wrap' => ['enabled' => true, 'tag' => 'div', 'attributes' => ['class' => 'table-wrap', 'tabindex' => '0']]],
            'external_link' => ['internal_hosts' => $internalHost, 'noopener' => 'external', 'noreferrer' => 'external'],
        ]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new GithubFlavoredMarkdownExtension());
        $environment->addExtension(new HeadingPermalinkExtension());
        $environment->addExtension(new ExternalLinkExtension());
        $environment->addExtension(new PhikiExtension(['light' => Theme::GithubLightHighContrast, 'dark' => Theme::EverforestDark]));

        $this->converter = new MarkdownConverter($environment);
    }

    /**
     * Gliederung für das Inhaltsverzeichnis: Überschriften der Ebenen 2 und 3 samt ID aus dem gerenderten HTML.
     *
     * @return list<array{level: int, id: string, text: string}>
     */
    public function outline(string $html): array
    {
        preg_match_all('#<h([23]) id="([^"]+)">(.*?)</h\1>#s', $html, $m, PREG_SET_ORDER);

        return array_map(fn(array $h) => [
            'level' => (int) $h[1],
            'id' => $h[2],
            'text' => trim(html_entity_decode(strip_tags($h[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
        ], $m);
    }

    public function render(string $markdown): string
    {
        $html = (string) $this->converter->convert($markdown);

        // Aufgabenlisten: Ohne Namen lesen Screenreader nur „Kontrollkästchen“ vor (WCAG 4.1.2).
        $html = strtr($html, ['<input checked' => '<input aria-label="Erledigt" checked', '<input disabled' => '<input aria-label="Offen" disabled']);

        // Scrollbare Codeblöcke müssen per Tastatur erreichbar sein (WCAG 2.1.1). Rohes HTML ist gestrippt, also nur eigene <pre>.
        return (string) preg_replace('/<pre(?=[\s>])/', '<pre tabindex="0"', $html);
    }
}
