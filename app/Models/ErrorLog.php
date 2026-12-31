<?php

declare(strict_types=1);

namespace Blocc\Models;

use Blocc\Core\JsonFile;

/**
 * Fehler im Betrieb, zusammengefasst nach Art und Codestelle (wie bei Sentry), nicht nach Text: „Beitrag 1 fehlt“ und „Beitrag 2 fehlt“ sind derselbe Fehler.
 *
 * @phpstan-type Entry array{id: string, source: string, type: string, message: string, file: string, line: int, where: string, first: int, last: int, count: int, resolved: bool}
 */
final class ErrorLog
{
    private const MAX = 100;
    private const MAX_JS = 30; // Meldungen aus Browsern sind fälschbar und dürfen echte nicht verdrängen
    private const KEEP_SECONDS = 90 * 86400;

    private readonly JsonFile $file;

    public function __construct(private readonly string $root)
    {
        $this->file = new JsonFile($root . '/storage/security/errors.json');
    }

    /**
     * @param 'php'|'js'|'module' $source
     * @param Entry|null $entry bekommt den gespeicherten Eintrag
     * @return 'new'|'back'|'known' back = war erledigt und ist wieder da
     */
    public function add(string $source, string $type, string $message, string $file, int $line, string $where, int $now, ?array &$entry = null): string
    {
        $file = $this->clean($file);
        $id = substr(hash('sha256', "$source|$type|$file|$line"), 0, 12);
        $old = null;
        $this->file->update(function (array $all) use (&$old, &$entry, $id, $source, $type, $message, $file, $line, $where, $now): array {
            $old = $all[$id] ?? null;
            $entry = [
                'id' => $id, 'source' => $source, 'type' => $this->clean($type), 'message' => $this->clean($message), 'file' => $file, 'line' => $line, 'where' => $this->clean($where),
                'first' => $old['first'] ?? $now, 'last' => $now, 'count' => ($old['count'] ?? 0) + 1, 'resolved' => false,
            ];
            $all = [$id => $entry] + $all; // vorn, damit er auch bei gleicher Uhrzeit der neueste ist
            uasort($all, fn(array $a, array $b): int => $b['last'] <=> $a['last']);
            $js = array_filter($all, fn(array $e): bool => $e['source'] === 'js');

            // Kennungen nur aus Ziffern sind für PHP Zahlen: ohne preserve_keys gingen sie verloren.
            return array_slice(array_diff_key($all, $js), 0, self::MAX, true) + array_slice($js, 0, self::MAX_JS, true);
        });

        return $old === null ? 'new' : ($old['resolved'] ? 'back' : 'known');
    }

    /** @return list<Entry> zuletzt aufgetretene zuerst */
    public function all(): array
    {
        /** @var list<Entry> $all */
        $all = array_values($this->file->read());
        usort($all, fn(array $a, array $b): int => $b['last'] <=> $a['last']);

        return $all;
    }

    public function open(): int
    {
        return count(array_filter($this->all(), fn(array $e): bool => !$e['resolved']));
    }

    public function resolve(string $id): void
    {
        $this->file->update(fn(array $all): array => isset($all[$id]) ? [$id => ['resolved' => true] + $all[$id]] + $all : $all);
    }

    public function prune(int $now): void
    {
        $this->file->update(fn(array $all): array => array_filter($all, fn(array $e): bool => $e['last'] > $now - self::KEEP_SECONDS));
    }

    /** @return array<int, string> Zeilennummer => Code rund um die Stelle; leer, wenn es dort nichts zu zeigen gibt */
    public function code(string $file, int $line): array
    {
        if (preg_match('#^(app|modules|public|themes)/[^\0]+\.(php|latte|js)\z#', $file) !== 1 || str_contains($file, '..') || !is_file("$this->root/$file")) {
            return [];
        }
        $lines = file("$this->root/$file", FILE_IGNORE_NEW_LINES) ?: [];
        $out = [];
        for ($n = max(1, $line - 2); $n <= min(count($lines), $line + 2); $n++) {
            $out[$n] = mb_strcut($lines[$n - 1], 0, 200);
        }

        return $out;
    }

    /** Ohne Serverpfad, E-Mail-Adressen und Zeilenumbrüche. */
    private function clean(string $text): string
    {
        $text = mb_scrub(str_replace([$this->root . '/', $this->root], '', $text));
        $text = (string) preg_replace(['/[\p{Cc}\s]+/u', '/[^\s@<>"\']+@[^\s@<>"\']+\.\w+/u'], [' ', '[E-Mail]'], $text);

        return mb_substr(trim($text), 0, 500);
    }
}
