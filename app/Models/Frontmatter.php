<?php

declare(strict_types=1);

namespace Blocc\Models;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/** Dateiformat von Beiträgen und Seiten: YAML zwischen zwei „---“-Zeilen, darunter Markdown. */
final class Frontmatter
{
    /** @return array{0: array<mixed>, 1: string, 2: string} [alle Angaben, geprüfter Titel, Text] */
    public static function parse(string $slug, string $raw): array
    {
        if (!preg_match('/\A---\R(.*?)\R---\R?(.*)\z/s', $raw, $m)) {
            throw new \InvalidArgumentException("$slug: Frontmatter fehlt");
        }
        try {
            $meta = Yaml::parse($m[1], Yaml::PARSE_DATETIME);
        } catch (ParseException $e) {
            throw new \InvalidArgumentException("$slug: Frontmatter ungültig: {$e->getMessage()}", previous: $e);
        }
        if (!is_array($meta)) {
            throw new \InvalidArgumentException("$slug: Frontmatter ungültig");
        }
        $title = $meta['title'] ?? null;
        if (!is_string($title) || trim($title) === '') {
            throw new \InvalidArgumentException("$slug: title fehlt");
        }

        return [$meta, trim($title), ltrim($m[2], "\r\n")];
    }

    /**
     * Umkehrung von parse(), immer mit LF-Zeilenenden.
     *
     * @param array<string, mixed> $meta
     */
    public static function dump(array $meta, string $body): string
    {
        return "---\n" . Yaml::dump($meta, 1, 2) . "---\n" . preg_replace('/\r\n?/', "\n", $body);
    }
}
