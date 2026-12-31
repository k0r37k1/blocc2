<?php

declare(strict_types=1);

namespace Blocc\Models;

/**
 * Erkennt Angriffe an der Adresse. Vorbild ist die unterste Stufe des OWASP Core Rule Set: wenige Regeln, die normale Besucher nicht treffen.
 * Formulartexte bleiben bewusst ungeprüft: In einem Blog über Technik stehen „../“ und „<?php“ ganz normal in Beiträgen und Kommentaren.
 */
final class Shield
{
    private const TRAVERSAL = '#(^|[/\\\\=])\.\.([/\\\\]|\z)#';
    private const INJECTION = '#\x00|\b(php|phar|expect|zip|glob|file|data)://|<\?(php|=)|<script\b|/etc/(passwd|shadow)|/proc/self/|\b(auto_prepend_file|allow_url_include)\b#i';
    /** Gibt es in Blocc 2 nicht; wer das aufruft, sucht Lücken anderer Programme. Zählt nur, wenn die Seite wirklich fehlt. */
    private const PROBE = '#/\.(env|git|svn|hg|aws|ssh|htaccess|htpasswd|vscode|idea)\b|/(wp-(login|config|admin)|xmlrpc|phpmyadmin|pma|adminer|phpinfo|cgi-bin|_ignition|telescope)\b|\.(php\d?|phtml|phar|aspx?|jsp|cgi)(/|\z)|\.(sql|bak)(\.(gz|zip|bz2))?\z#i';

    /** @return 'traversal'|'injection'|'probe'|null */
    public static function attack(string $uri, int $status): ?string
    {
        [$path, $query] = explode('?', $uri, 2) + ['', ''];
        $path = self::decode($path);
        // Im Suchfeld darf alles stehen.
        $text = $path . "\n" . (rtrim($path, '/') === '/suche' ? '' : self::decode(str_replace('+', ' ', $query)));

        return match (true) {
            preg_match(self::TRAVERSAL, str_replace("\n", '=', $text)) === 1 => 'traversal',
            preg_match(self::INJECTION, $text) === 1 => 'injection',
            $status === 404 && $path !== '/index.php' && preg_match(self::PROBE, $path) === 1 => 'probe',
            default => null,
        };
    }

    /** Zweimal, weil Angreifer doppelt kodieren. */
    private static function decode(string $text): string
    {
        return rawurldecode(rawurldecode($text));
    }
}
