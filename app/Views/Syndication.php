<?php

declare(strict_types=1);

namespace Blocc\Views;

use Blocc\Core\Slug;
use Blocc\Models\Page;
use Blocc\Models\Post;

/** Atom-Feed (RFC 4287) und Sitemap (sitemaps.org) als String; kein XML-Paket nötig. */
final class Syndication
{
    private const FEED_LIMIT = 20;

    /** @param list<Post> $posts neueste zuerst; @param \Closure(Post): string $html */
    public static function atom(array $posts, string $title, string $baseUrl, string $author, \Closure $html): string
    {
        $posts = array_slice($posts, 0, self::FEED_LIMIT);
        $updated = $posts ? ($posts[0]->updated ?? $posts[0]->date)->format(DATE_ATOM) : gmdate(DATE_ATOM);
        $xml = '<?xml version="1.0" encoding="utf-8"?>' . "\n"
            . '<feed xmlns="http://www.w3.org/2005/Atom" xml:lang="de">' . "\n"
            . '<title>' . self::esc($title) . "</title>\n"
            . '<link href="' . self::esc("$baseUrl/") . "\"/>\n"
            . '<link rel="self" href="' . self::esc("$baseUrl/feed") . "\"/>\n"
            . '<id>' . self::esc("$baseUrl/") . "</id>\n"
            . "<updated>$updated</updated>\n"
            . '<author><name>' . self::esc($author) . "</name></author>\n";

        foreach ($posts as $post) {
            $url = "$baseUrl/blog/$post->slug";
            $xml .= "<entry>\n"
                . '<title>' . self::esc($post->title) . "</title>\n"
                . '<link href="' . self::esc($url) . "\"/>\n"
                . '<id>' . self::esc($url) . "</id>\n"
                . '<updated>' . ($post->updated ?? $post->date)->format(DATE_ATOM) . "</updated>\n"
                . '<published>' . $post->date->format(DATE_ATOM) . "</published>\n"
                . ($post->summary !== '' ? '<summary>' . self::esc($post->summary) . "</summary>\n" : '')
                . '<content type="html">' . self::esc($html($post)) . "</content>\n"
                . "</entry>\n";
        }

        return $xml . "</feed>\n";
    }

    /**
     * @param list<Post> $posts
     * @param list<Page> $pages
     */
    public static function sitemap(array $posts, string $baseUrl, array $pages = []): string
    {
        $tags = [];
        $categories = [];
        $urls = [["$baseUrl/", null], ["$baseUrl/archiv", null]];
        foreach ($posts as $post) {
            $urls[] = ["$baseUrl/blog/$post->slug", ($post->updated ?? $post->date)->format('Y-m-d')];
            $post->category !== '' && $categories[Slug::make($post->category)] = true;
            foreach ($post->tags as $tag) {
                $tags[Slug::make($tag)] = true;
            }
        }
        foreach ($pages as $page) {
            $urls[] = ["$baseUrl/$page->slug", null];
        }
        foreach (array_keys($categories) as $category) {
            $urls[] = ["$baseUrl/kategorie/$category", null];
        }
        foreach (array_keys($tags) as $tag) {
            $urls[] = ["$baseUrl/tag/$tag", null];
        }

        $xml = '<?xml version="1.0" encoding="utf-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($urls as [$loc, $lastmod]) {
            $xml .= '<url><loc>' . self::esc($loc) . '</loc>' . ($lastmod ? "<lastmod>$lastmod</lastmod>" : '') . "</url>\n";
        }

        return $xml . "</urlset>\n";
    }

    /** Entfernt in XML 1.0 unzulässige Zeichen und maskiert die Sonderzeichen. */
    private static function esc(string $text): string
    {
        $text = (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);

        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
