<?php

declare(strict_types=1);

namespace Blocc\Models;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/** Eine statische Seite (Impressum, Über mich …): YAML-Frontmatter + Markdown, erreichbar unter /<slug>. */
final readonly class Page
{
    public function __construct(
        public string $slug,
        public string $title,
        public string $body,
        public bool $nav,
        public bool $footer,
        public int $order,
        public bool $draft = false,
    ) {}

    public static function parse(string $slug, string $raw): self
    {
        if (!preg_match('/\A---\R(.*?)\R---\R?(.*)\z/s', $raw, $m)) {
            throw new \InvalidArgumentException("$slug: Frontmatter fehlt");
        }
        try {
            $meta = Yaml::parse($m[1]);
        } catch (ParseException $e) {
            throw new \InvalidArgumentException("$slug: Frontmatter ungültig: {$e->getMessage()}", previous: $e);
        }
        $title = is_array($meta) ? ($meta['title'] ?? null) : null;
        if (!is_string($title) || trim($title) === '') {
            throw new \InvalidArgumentException("$slug: title fehlt");
        }

        return new self($slug, trim($title), ltrim($m[2], "\r\n"), (bool) ($meta['nav'] ?? false), (bool) ($meta['footer'] ?? false), (int) ($meta['order'] ?? 0), (bool) ($meta['draft'] ?? false));
    }

    public function toMarkdown(): string
    {
        $meta = ['title' => $this->title];
        $this->nav && $meta['nav'] = true;
        $this->footer && $meta['footer'] = true;
        $this->order !== 0 && $meta['order'] = $this->order;
        $this->draft && $meta['draft'] = true;

        return "---\n" . Yaml::dump($meta, 1, 2) . "---\n" . preg_replace('/\r\n?/', "\n", $this->body);
    }
}
