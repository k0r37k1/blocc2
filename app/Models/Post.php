<?php declare(strict_types=1);

namespace Blocc\Models;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/** Ein Beitrag: YAML-Frontmatter + Markdown-Body (Format wie Grav, Kirby, Hugo, Jekyll). */
final readonly class Post
{
    private const WORDS_PER_MINUTE = 200;

    /**
     * @param list<string> $tags
     * @param list<string> $aliases frühere Adressen (Slugs), die auf diesen Beitrag weiterleiten
     */
    public function __construct(
        public string $slug,
        public string $title,
        public \DateTimeImmutable $date,
        public ?\DateTimeImmutable $updated,
        public array $tags,
        public string $summary,
        public bool $draft,
        public string $body,
        public string $category = '',
        public string $image = '',
        public string $imageAlt = '',
        public array $aliases = [],
    ) {}

    /** Kopie mit geänderten Feldern, benannt wie im Konstruktor: $post->with(category: 'Neu'). */
    public function with(mixed ...$changes): self
    {
        return new self(...array_merge(get_object_vars($this), $changes));
    }

    public static function parse(string $slug, string $raw): self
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

        return new self(
            slug: $slug,
            title: trim($title),
            date: self::date($slug, $meta['date'] ?? null),
            updated: isset($meta['updated']) ? self::date($slug, $meta['updated']) : null,
            tags: array_values(array_map('strval', (array) ($meta['tags'] ?? []))),
            summary: trim((string) ($meta['summary'] ?? '')),
            draft: (bool) ($meta['draft'] ?? false),
            body: ltrim($m[2], "\r\n"),
            category: trim((string) ($meta['category'] ?? '')),
            image: trim((string) ($meta['image'] ?? '')),
            imageAlt: trim((string) ($meta['image_alt'] ?? '')),
            aliases: array_values(array_filter(array_map('strval', (array) ($meta['aliases'] ?? [])), fn (string $a): bool => preg_match('/^[a-z0-9-]+$/', $a) === 1)),
        );
    }

    /** Umkehrung von parse(): Frontmatter (nur gesetzte Felder) + Body, immer mit LF-Zeilenenden. */
    public function toMarkdown(): string
    {
        $meta = ['title' => $this->title, 'date' => self::format($this->date)];
        if ($this->updated !== null) {
            $meta['updated'] = self::format($this->updated);
        }
        if ($this->category !== '') {
            $meta['category'] = $this->category;
        }
        if ($this->image !== '') {
            $meta['image'] = $this->image;
            $meta['image_alt'] = $this->imageAlt;
        }
        if ($this->tags !== []) {
            $meta['tags'] = $this->tags;
        }
        if ($this->aliases !== []) {
            $meta['aliases'] = $this->aliases;
        }
        if ($this->summary !== '') {
            $meta['summary'] = $this->summary;
        }
        if ($this->draft) {
            $meta['draft'] = true;
        }

        return "---\n" . Yaml::dump($meta, 1, 2) . "---\n" . preg_replace('/\r\n?/', "\n", $this->body);
    }

    /** Kurzfassung für Karten und Meta-Beschreibung: die eigene, sonst der Textanfang ohne Markdown, an einer Wortgrenze gekürzt. */
    public function excerpt(int $max = 160): string
    {
        if ($this->summary !== '') {
            return $this->summary;
        }
        $text = (string) preg_replace('/```.*?```/s', ' ', $this->body);
        $text = (string) preg_replace('/!\[[^\]]*\]\([^)]*\)/', ' ', $text);
        $text = (string) preg_replace('/\[([^\]]*)\]\([^)]*\)/', '$1', $text);
        $text = (string) preg_replace('/^\s{0,3}(?:#{1,6}|>|[-*+]|\d+\.)\s+/m', '', $text);
        $text = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/\*{1,3}|`|~~|__/', '', $text)));
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space === false ? $cut : mb_substr($cut, 0, $space), " ,.;:!?-–") . '…';
    }

    public function readingMinutes(): int
    {
        $words = preg_match_all('/\p{L}[\p{L}\p{N}\'-]*/u', $this->body);

        return max(1, (int) ceil($words / self::WORDS_PER_MINUTE));
    }

    private static function format(\DateTimeImmutable $date): string
    {
        return $date->format($date->format('H:i') === '00:00' ? 'Y-m-d' : 'Y-m-d H:i');
    }

    private static function date(string $slug, mixed $value): \DateTimeImmutable
    {
        if ($value instanceof \DateTimeInterface) {
            return new \DateTimeImmutable($value->format('Y-m-d H:i:s'));
        }
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $value)) {
            return new \DateTimeImmutable($value);
        }

        throw new \InvalidArgumentException("$slug: date fehlt oder ungültig (YYYY-MM-DD[ HH:MM])");
    }
}
