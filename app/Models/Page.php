<?php

declare(strict_types=1);

namespace Blocc\Models;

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
        [$meta, $title, $body] = Frontmatter::parse($slug, $raw);

        return new self($slug, $title, $body, (bool) ($meta['nav'] ?? false), (bool) ($meta['footer'] ?? false), (int) ($meta['order'] ?? 0), (bool) ($meta['draft'] ?? false));
    }

    public function toMarkdown(): string
    {
        $meta = ['title' => $this->title];
        $this->nav && $meta['nav'] = true;
        $this->footer && $meta['footer'] = true;
        $this->order !== 0 && $meta['order'] = $this->order;
        $this->draft && $meta['draft'] = true;

        return Frontmatter::dump($meta, $this->body);
    }
}
