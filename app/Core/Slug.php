<?php

declare(strict_types=1);

namespace Blocc\Core;

/** URL-Slugs. Eigene Tabelle statt ext-intl, weil intl auf Shared Hosting fehlen kann. */
final class Slug
{
    /** Höchstlänge einer selbst gewählten Adresse; lässt Platz für Endungen wie „-kopie-2“. */
    public const MAX = 200;
    private const SHORT = 80;
    private const MAP = [
        'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss',
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'å' => 'a', 'æ' => 'ae',
        'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ø' => 'o', 'œ' => 'oe',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ý' => 'y', 'ÿ' => 'y',
    ];

    /** Darf das eine Adresse und damit ein Ordnername sein? */
    public static function valid(string $slug): bool
    {
        return preg_match('/^[a-z0-9-]+\z/', $slug) === 1;
    }

    /** Für Ordner- und Dateinamen: Dateisysteme erlauben höchstens 255 Bytes. Gekürzt wird möglichst zwischen zwei Wörtern. */
    public static function short(string $text): string
    {
        $slug = self::make($text);
        if (strlen($slug) <= self::SHORT) {
            return $slug;
        }
        $cut = strrpos(substr($slug, 0, self::SHORT + 1), '-');

        return substr($slug, 0, $cut === false ? self::SHORT : $cut);
    }

    public static function make(string $text): string
    {
        $text = strtr(mb_strtolower($text), self::MAP);
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', $text), '-');

        // Schrift ohne lateinische Buchstaben (z. B. Japanisch) ergäbe nichts: dann ein stabiler Kurzname aus dem Text.
        return $slug === '' && preg_match('/[\p{L}\p{N}]/u', $text) === 1 ? 'x-' . substr(sha1($text), 0, 8) : $slug;
    }
}
