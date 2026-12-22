<?php

declare(strict_types=1);

namespace Blocc\Core;

/** Regex-Tabelle, Reihenfolge zählt. URLs wie im alten blocc (kein Redirect nötig). */
final class Router
{
    private const ROUTES = [
        'home' => '#^/$#',
        'post' => '#^/blog/(?<slug>[a-z0-9-]+)$#',
        'tag' => '#^/tag/(?<tag>[a-z0-9-]+)(?:/seite/(?<page>[1-9][0-9]*))?$#',
        'category' => '#^/kategorie/(?<category>[a-z0-9-]+)(?:/seite/(?<page>[1-9][0-9]*))?$#',
        'search' => '#^/suche$#',
        'page' => '#^/seite/(?<page>[1-9][0-9]*)$#',
        'oldpage' => '#^/seite/(?<slug>[a-z0-9-]+)$#',
        'robots' => '#^/robots\.txt$#',
        'archive' => '#^/archiv$#',
        'feed' => '#^/feed$#',
        'sitemap' => '#^/sitemap\.xml$#',
        'legacy' => '#^/(?<slug>[a-z0-9-]+)$#',
    ];

    public function match(string $path): ?Route
    {
        foreach (self::ROUTES as $name => $pattern) {
            if (preg_match($pattern, $path, $m)) {
                return new Route($name, array_filter($m, is_string(...), ARRAY_FILTER_USE_KEY));
            }
        }

        return null;
    }
}
