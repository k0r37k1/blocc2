<?php declare(strict_types=1);

namespace Blocc\Models;

use Blocc\Core\AtomicFile;
use Blocc\Core\Folder;

/** Liest und schreibt content/pages/<slug>/page.md. Kaputte Seiten werden übersprungen und in errors() gemeldet. */
final class PageRepository
{
    private const SLUG = '/^[a-z0-9-]+$/';
    /** Adressen, die schon Routen sind oder Ordner im Web-Root: eine Seite damit wäre nie erreichbar. */
    private const RESERVED = ['admin', 'archiv', 'feed', 'sitemap', 'suche', 'seite', 'blog', 'tag', 'kategorie', 'assets', 'uploads', 'index'];

    /** @var list<Page>|null */
    private ?array $loaded = null;
    /** @var list<string> */
    private array $errors = [];

    public function __construct(private readonly string $dir) {}

    /**
     * Veröffentlichte Seiten, nach Reihenfolge, dann Titel.
     *
     * @return list<Page>
     */
    public function all(): array
    {
        return array_values(array_filter($this->every(), fn (Page $p): bool => !$p->draft));
    }

    /**
     * Admin-Sicht von all(): auch Entwürfe.
     *
     * @return list<Page>
     */
    public function every(): array
    {
        return $this->loaded ??= $this->load();
    }

    public function find(string $slug): ?Page
    {
        $page = $this->get($slug);

        return $page === null || $page->draft ? null : $page;
    }

    /** Admin-Sicht von find(): liefert auch Entwürfe. */
    public function get(string $slug): ?Page
    {
        foreach ($this->every() as $page) {
            if ($page->slug === $slug) {
                return $page;
            }
        }

        return null;
    }

    public function exists(string $slug): bool
    {
        return preg_match(self::SLUG, $slug) === 1 && is_file("$this->dir/$slug/page.md");
    }

    /** Löscht den Seitenordner endgültig. @return bool false, wenn es die Seite nicht gibt oder der Name ungültig ist */
    public function delete(string $slug): bool
    {
        if (!$this->exists($slug)) {
            return false;
        }
        Folder::remove("$this->dir/$slug");
        $this->loaded = null;

        return true;
    }

    public function isReserved(string $slug): bool
    {
        return in_array($slug, self::RESERVED, true);
    }

    public function save(Page $page): void
    {
        if (preg_match(self::SLUG, $page->slug) !== 1) {
            throw new \InvalidArgumentException('Slug muss aus [a-z0-9-] bestehen');
        }
        AtomicFile::write("$this->dir/$page->slug/page.md", $page->toMarkdown());
        $this->loaded = null;
        $this->errors = [];
    }

    /** @return list<string> */
    public function errors(): array
    {
        $this->every();

        return $this->errors;
    }

    /** @return list<Page> */
    private function load(): array
    {
        $pages = [];
        foreach (glob($this->dir . '/*/page.md') ?: [] as $file) {
            $slug = basename(dirname($file));
            try {
                if (preg_match(self::SLUG, $slug) !== 1) {
                    throw new \InvalidArgumentException("$slug: Ordnername muss [a-z0-9-] sein");
                }
                $pages[] = Page::parse($slug, (string) file_get_contents($file));
            } catch (\InvalidArgumentException $e) {
                $this->errors[] = $e->getMessage();
            }
        }
        usort($pages, fn (Page $a, Page $b) => [$a->order, mb_strtolower($a->title)] <=> [$b->order, mb_strtolower($b->title)]);

        return $pages;
    }
}
