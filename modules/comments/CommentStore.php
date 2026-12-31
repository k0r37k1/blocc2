<?php

declare(strict_types=1);

namespace Blocc\Modules\Comments;

use Blocc\Core\AtomicFile;

/**
 * Kommentare als Dateien: je Beitrag eine <slug>.json, dazu _settings.json. Bewusst ohne IP-Adresse.
 *
 * @phpstan-type Comment array{id: string, parent: string, name: string, text: string, time: int, approved: bool, author: bool, token: string, email?: string, website?: string, deleted?: bool}
 */
final class CommentStore
{
    public const EDIT_SECONDS = 3600;

    public function __construct(private readonly string $dir) {}

    /** @return array{enabled: bool, moderated: bool} */
    public function settings(): array
    {
        $file = $this->dir . '/_settings.json';
        $saved = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return ['enabled' => ($saved['enabled'] ?? false) === true, 'moderated' => ($saved['moderated'] ?? true) === true];
    }

    public function saveSettings(bool $enabled, bool $moderated): void
    {
        AtomicFile::write($this->dir . '/_settings.json', json_encode(['enabled' => $enabled, 'moderated' => $moderated], JSON_THROW_ON_ERROR));
    }

    /** @return list<Comment> alle Kommentare eines Beitrags, auch offene, in der Reihenfolge des Eingangs */
    public function of(string $slug): array
    {
        $file = $this->file($slug);

        return is_file($file) ? json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : [];
    }

    /** @return list<array{slug: string, comment: Comment}> alle Kommentare aller Beiträge: offene zuerst, dann neue vor alten */
    public function every(): array
    {
        $all = [];
        foreach (glob($this->dir . '/[!_]*.json') ?: [] as $file) {
            $slug = basename($file, '.json');
            foreach ($this->of($slug) as $comment) {
                isset($comment['deleted']) || $all[] = ['slug' => $slug, 'comment' => $comment];
            }
        }
        usort($all, fn(array $a, array $b): int => [$a['comment']['approved'], $b['comment']['time']] <=> [$b['comment']['approved'], $a['comment']['time']]);

        return $all;
    }

    /** shortcut: liest alle Dateien; bei Tausenden Kommentaren besser eine eigene Zählerdatei. */
    public function pending(): int
    {
        return count(array_filter($this->every(), fn(array $row): bool => !$row['comment']['approved']));
    }

    /** @return list<array{comment: Comment, replies: list<Comment>}> was Besucher sehen: Neues oben, Antworten in Lesereihenfolge */
    public function tree(string $slug): array
    {
        $visible = array_filter($this->of($slug), fn(array $c): bool => $c['approved']);
        $tree = [];
        foreach ($visible as $comment) {
            if ($comment['parent'] === '') {
                $replies = array_values(array_filter($visible, fn(array $c): bool => $c['parent'] === $comment['id']));
                isset($comment['deleted']) && $replies === [] || $tree[] = ['comment' => $comment, 'replies' => $replies];
            }
        }

        return array_reverse($tree);
    }

    /**
     * Es gibt nur eine Ebene Antworten. Verweist $parent nicht auf einen sichtbaren Kommentar der ersten Ebene, steht der neue für sich.
     *
     * @param array{email?: string, website?: string} $contact freiwillig; nach der E-Mail fragt das Formular seit 1.2.0 nicht mehr
     * @return array{id: string, token: string} mit dem Token kann der Verfasser seinen Kommentar eine Zeit lang ändern
     */
    public function add(string $slug, string $name, string $text, string $parent, bool $approved, bool $author, int $now, array $contact = []): array
    {
        $id = bin2hex(random_bytes(6));
        $token = bin2hex(random_bytes(16));
        $this->change($slug, function (array $all) use ($id, $token, $name, $text, $parent, $approved, $author, $now, $contact): array {
            $found = array_filter($all, fn(array $c): bool => $c['id'] === $parent && $c['parent'] === '' && $c['approved']);
            $all[] = ['id' => $id, 'parent' => $found === [] ? '' : $parent, 'name' => $name, 'text' => $text, 'time' => $now, 'approved' => $approved, 'author' => $author, 'token' => hash('sha256', $token)] + $contact;

            return $all;
        });

        return ['id' => $id, 'token' => $token];
    }

    public function owns(string $slug, string $id, string $token, int $now): bool
    {
        return array_any($this->of($slug), fn(array $c): bool => $c['id'] === $id && !isset($c['deleted'])
            && hash_equals($c['token'], hash('sha256', $token)) && $now - $c['time'] <= self::EDIT_SECONDS);
    }

    public function edit(string $slug, string $id, string $text, bool $approved): void
    {
        $this->change($slug, fn(array $all): array => array_map(fn(array $c): array => $c['id'] === $id ? ['text' => $text, 'approved' => $approved] + $c : $c, $all));
    }

    public function approve(string $slug, string $id): void
    {
        $this->change($slug, fn(array $all): array => array_map(fn(array $c): array => $c['id'] === $id ? ['approved' => true] + $c : $c, $all));
    }

    /** Antworten anderer bleiben stehen: Dann wird der Kommentar nur geleert, und der Platzhalter geht mit der letzten Antwort. */
    public function delete(string $slug, string $id): void
    {
        $this->change($slug, function (array $all) use ($id): array {
            $all = array_map(fn(array $c): array => $c['id'] === $id ? ['name' => '', 'text' => '', 'token' => '', 'approved' => true, 'deleted' => true] + array_diff_key($c, ['email' => 1, 'website' => 1]) : $c, $all);
            $all = array_filter($all, fn(array $c): bool => !isset($c['deleted']) || $c['parent'] === '');
            $parents = array_column($all, 'parent');

            return array_filter($all, fn(array $c): bool => !isset($c['deleted']) || in_array($c['id'], $parents, true));
        });
    }

    /** Löscht die E-Mail-Adressen, die das Formular früher abgefragt hat. Kommentare bleiben. */
    public function forgetEmails(): void
    {
        foreach (array_unique(array_column($this->every(), 'slug')) as $slug) {
            $this->change($slug, fn(array $all): array => array_map(fn(array $c): array => array_diff_key($c, ['email' => 1]), $all));
        }
    }

    public function move(string $from, string $to): void
    {
        $moved = $this->of($from);
        $moved === [] || $this->change($to, fn(array $all): array => [...$all, ...$moved]);
        $this->remove($from);
    }

    public function remove(string $slug): void
    {
        is_file($this->file($slug)) && unlink($this->file($slug));
    }

    /** Lesen, ändern, schreiben unter einer Sperre, damit zwei gleichzeitige Kommentare beide ankommen. @param \Closure(list<Comment>): array<Comment> $change */
    private function change(string $slug, \Closure $change): void
    {
        is_dir($this->dir) || mkdir($this->dir, 0o755, true) || is_dir($this->dir) || throw new \RuntimeException("Verzeichnis nicht anlegbar: $this->dir");
        $lock = fopen($this->dir . '/.lock', 'c') ?: throw new \RuntimeException('Sperrdatei nicht öffnbar');
        flock($lock, LOCK_EX);
        try {
            $all = array_values($change($this->of($slug)));
            $all === [] ? $this->remove($slug) : AtomicFile::write($this->file($slug), json_encode($all, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        } finally {
            fclose($lock);
        }
    }

    private function file(string $slug): string
    {
        return preg_match('/^[a-z0-9-]+\z/', $slug) === 1 ? "$this->dir/$slug.json" : throw new \InvalidArgumentException('Ungültiger Slug');
    }
}
