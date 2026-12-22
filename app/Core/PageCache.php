<?php

declare(strict_types=1);

namespace Blocc\Core;

/** Statische HTML-Dateien pro URL-Pfad. Dateiname = Hash, daher kein Path-Traversal. Schreiben atomar (AtomicFile). */
final class PageCache
{
    /**
     * @param \Closure(): int|null $clock Uhr (für Tests); Standard time()
     * @param string $version Stand der Module: Bei einem anderen Stand gelten die alten Seiten nicht mehr
     */
    public function __construct(private readonly string $dir, private readonly ?\Closure $clock = null, private readonly string $version = '') {}

    public function read(string $urlPath): ?string
    {
        $this->dropIfExpired();
        $file = $this->file($urlPath);

        return is_file($file) ? (file_get_contents($file) ?: null) : null;
    }

    public function write(string $urlPath, string $html): void
    {
        AtomicFile::write($this->file($urlPath), $html);
    }

    /** Zeitpunkt, ab dem der Cache verworfen wird, weil dann ein geplanter Beitrag erscheint; spätestens zum Jahreswechsel (Jahr im Footer). */
    public function expireAt(?int $timestamp): void
    {
        $newYear = (int) mktime(0, 0, 0, 1, 1, (int) date('Y', $this->now()) + 1);
        AtomicFile::write($this->dir . '/expires.txt', (string) min($timestamp ?? $newYear, $newYear));
    }

    public function clear(): void
    {
        foreach (glob($this->dir . '/*.html') ?: [] as $file) {
            unlink($file);
        }
    }

    private function dropIfExpired(): void
    {
        $file = $this->dir . '/expires.txt';
        $at = is_file($file) ? (int) file_get_contents($file) : null;
        if ($at !== null && $this->now() >= $at) {
            $this->clear();
            @unlink($file);
        }
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }

    private function file(string $urlPath): string
    {
        return $this->dir . '/' . hash('sha256', $this->version . $urlPath) . '.html';
    }
}
