<?php

declare(strict_types=1);

namespace Blocc\Models;

use Blocc\Core\AtomicFile;
use Blocc\Core\Folder;
use Blocc\Core\Slug;

/** Liest und schreibt content/posts/<slug>/post.md. Kaputte Beiträge werden übersprungen und in errors() gemeldet. */
final class PostRepository
{
    /** @var list<Post>|null alle gültigen Beiträge, auch Entwürfe und geplante, neueste zuerst */
    private ?array $every = null;
    /** @var list<string> */
    private array $errors = [];

    public function __construct(
        private readonly string $dir,
        private readonly \DateTimeImmutable $now = new \DateTimeImmutable(),
    ) {}

    /** @return list<Post> veröffentlichte Beiträge, neueste zuerst */
    public function all(): array
    {
        return array_values(array_filter($this->every(), fn(Post $p) => !$p->draft && $p->date <= $this->now));
    }

    /** @return list<Post> Admin-Sicht: auch Entwürfe und geplante Beiträge */
    public function every(): array
    {
        return $this->every ??= $this->load();
    }

    public function find(string $slug): ?Post
    {
        foreach ($this->all() as $post) {
            if ($post->slug === $slug) {
                return $post;
            }
        }

        return null;
    }

    /** Veröffentlichter Beitrag, der früher unter dieser Adresse lag (nach einer Slug-Änderung). */
    public function findByAlias(string $alias): ?Post
    {
        foreach ($this->all() as $post) {
            if (in_array($alias, $post->aliases, true)) {
                return $post;
            }
        }

        return null;
    }

    /** Admin-Sicht von find(): liefert auch Entwürfe und geplante Beiträge. */
    public function get(string $slug): ?Post
    {
        foreach ($this->every() as $post) {
            if ($post->slug === $slug) {
                return $post;
            }
        }

        return null;
    }

    /** Löscht den Beitragsordner endgültig. @return bool false, wenn es den Beitrag nicht gibt oder der Name ungültig ist */
    public function delete(string $slug): bool
    {
        if (!$this->exists($slug)) {
            return false;
        }
        Folder::remove("$this->dir/$slug");
        $this->every = null;

        return true;
    }

    /** Der nächste Zeitpunkt, an dem ein geplanter (nicht als Entwurf markierter) Beitrag erscheint. */
    public function nextScheduled(): ?\DateTimeImmutable
    {
        $next = null;
        foreach ($this->every() as $post) {
            if (!$post->draft && $post->date > $this->now && ($next === null || $post->date < $next)) {
                $next = $post->date;
            }
        }

        return $next;
    }

    /**
     * Kategorie in allen Beiträgen umbenennen (Treffer nach Slug, also auch „kueche“ für „Küche“); leer entfernt sie.
     * Heißt das Ziel schon so, fallen beide zusammen.
     *
     * @return int Zahl der geänderten Beiträge
     */
    public function renameCategory(string $from, string $to): int
    {
        $slug = Slug::make($from);
        $count = 0;
        foreach ($this->every() as $post) {
            if ($post->category !== '' && Slug::make($post->category) === $slug) {
                $this->save($post->with(category: trim($to)));
                $count++;
            }
        }

        return $count;
    }

    /** Tag in allen Beiträgen umbenennen oder (leer) entfernen; Doppelte nach dem Zusammenführen fallen weg. */
    public function renameTag(string $from, string $to): int
    {
        $slug = Slug::make($from);
        $to = trim($to);
        $count = 0;
        foreach ($this->every() as $post) {
            if (!in_array($slug, array_map(Slug::make(...), $post->tags), true)) {
                continue;
            }
            $tags = [];
            $seen = [];
            foreach ($post->tags as $tag) {
                $name = Slug::make($tag) === $slug ? $to : $tag;
                if ($name !== '' && !isset($seen[Slug::make($name)])) {
                    $seen[Slug::make($name)] = true;
                    $tags[] = $name;
                }
            }
            $this->save($post->with(tags: $tags));
            $count++;
        }

        return $count;
    }

    public function exists(string $slug): bool
    {
        return Slug::valid($slug) && is_file("$this->dir/$slug/post.md");
    }

    public function save(Post $post): void
    {
        if (!Slug::valid($post->slug)) {
            throw new \InvalidArgumentException('Slug muss aus [a-z0-9-] bestehen');
        }
        AtomicFile::write("$this->dir/$post->slug/post.md", $post->toMarkdown());
        $this->every = null;
        $this->errors = [];
    }

    /**
     * @param string $tag Tag-Slug (siehe Slug::make)
     * @return list<Post>
     */
    public function byTag(string $tag): array
    {
        return array_values(array_filter($this->all(), fn(Post $p) => in_array($tag, array_map(Slug::make(...), $p->tags), true)));
    }

    /**
     * @param string $category Kategorie-Slug (siehe Slug::make)
     * @return list<Post>
     */
    public function byCategory(string $category): array
    {
        return array_values(array_filter($this->all(), fn(Post $p) => $p->category !== '' && Slug::make($p->category) === $category));
    }

    /**
     * Einfache Volltextsuche: jedes Wort muss in Titel, Kurzfassung, Tags oder Text vorkommen (Groß-/Kleinschreibung egal).
     *
     * @return list<Post>
     */
    public function search(string $query): array
    {
        $words = preg_split('/\s+/u', self::fold(trim($query)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return [];
        }

        return array_values(array_filter($this->all(), function (Post $p) use ($words): bool {
            $haystack = self::fold(implode("\n", [$p->title, $p->summary, $p->category, implode(' ', $p->tags), $p->body]));
            $tokens = null;
            foreach ($words as $word) {
                if (str_contains($haystack, $word)) {
                    continue;
                }
                // Tippfehler nur ab vier Zeichen verzeihen, sonst trifft „ab“ fast alles.
                if (mb_strlen($word) < 4) {
                    return false;
                }
                $tokens ??= array_unique(preg_split('/[^\p{L}\p{N}]+/u', $haystack, -1, PREG_SPLIT_NO_EMPTY) ?: []);
                if (!array_any($tokens, fn(string $t): bool => self::near($word, $t))) { // hört beim ersten Treffer auf
                    return false;
                }
            }

            return true;
        }));
    }

    /** Kleinschreibung und deutsche Umlaute auf ae/oe/ue/ss, damit „über“ und „ueber“ dasselbe sind. */
    private static function fold(string $text): string
    {
        return strtr(mb_strtolower($text), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
    }

    /** Ein Fehler (ab acht Zeichen zwei): ein Buchstabe zu viel, zu wenig, falsch oder zwei Nachbarn vertauscht. */
    private static function near(string $word, string $token): bool
    {
        $limit = strlen($word) >= 8 ? 2 : 1;
        if (abs(strlen($word) - strlen($token)) > $limit) {
            return false;
        }
        if (levenshtein($word, $token) <= $limit) {
            return true;
        }
        for ($i = 0; $i < strlen($word) - 1; $i++) {
            if (substr_replace($word, $word[$i + 1] . $word[$i], $i, 2) === $token) {
                return true;
            }
        }

        return false;
    }

    /**
     * Vorheriger (älterer) und nächster (neuerer) veröffentlichter Beitrag; Entwürfe und Geplantes zählen nicht.
     *
     * @return array{older: ?Post, newer: ?Post}
     */
    public function neighbours(Post $post): array
    {
        $all = $this->all();
        foreach ($all as $i => $other) {
            if ($other->slug === $post->slug) {
                return ['older' => $all[$i + 1] ?? null, 'newer' => $i > 0 ? $all[$i - 1] : null];
            }
        }

        return ['older' => null, 'newer' => null];
    }

    /**
     * Passende Beiträge: ein gemeinsamer Tag zählt 1, dieselbe Kategorie 2; bei Gleichstand der neuere zuerst.
     *
     * @return list<Post>
     */
    public function related(Post $post, int $limit = 3): array
    {
        $tags = array_map(Slug::make(...), $post->tags);
        $scored = [];
        foreach ($this->all() as $other) {
            if ($other->slug === $post->slug) {
                continue;
            }
            $score = count(array_intersect($tags, array_map(Slug::make(...), $other->tags)))
                + ($post->category !== '' && Slug::make($other->category) === Slug::make($post->category) ? 2 : 0);
            if ($score > 0) {
                $scored[] = [$score, $other];
            }
        }
        // all() ist neueste zuerst und usort stabil: gleiche Punktzahl behält diese Reihenfolge.
        usort($scored, fn(array $a, array $b) => $b[0] <=> $a[0]);

        return array_map(fn(array $s) => $s[1], array_slice($scored, 0, $limit));
    }

    /**
     * Kategorien und Tags mit Anzahl, nach Name sortiert. „Küche“ und „kueche“ sind dasselbe; angezeigt wird die Schreibweise im ersten Beitrag.
     *
     * @param list<Post> $posts
     * @return array{categories: list<array{name: string, slug: string, count: int}>, tags: list<array{name: string, slug: string, count: int}>}
     */
    public static function terms(array $posts): array
    {
        $count = static function (array $names): array {
            $terms = [];
            foreach ($names as $name) {
                $slug = Slug::make($name);
                $terms[$slug] ??= ['name' => $name, 'slug' => $slug, 'count' => 0];
                $terms[$slug]['count']++;
            }
            usort($terms, fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

            return $terms;
        };

        return [
            'categories' => $count(array_filter(array_column($posts, 'category'), fn(string $name): bool => $name !== '')),
            'tags' => $count(array_merge(...array_column($posts, 'tags'))),
        ];
    }

    /** @return list<string> */
    public function errors(): array
    {
        $this->every();

        return $this->errors;
    }

    /** @return list<Post> */
    private function load(): array
    {
        $posts = [];
        foreach (glob($this->dir . '/*/post.md') ?: [] as $file) {
            $slug = basename(dirname($file));
            try {
                if (!Slug::valid($slug)) {
                    throw new \InvalidArgumentException("$slug: Ordnername muss [a-z0-9-] sein");
                }
                $posts[] = Post::parse($slug, (string) file_get_contents($file));
            } catch (\InvalidArgumentException $e) {
                $this->errors[] = $e->getMessage();
            }
        }
        usort($posts, fn(Post $a, Post $b) => $b->date <=> $a->date);

        return $posts;
    }
}
