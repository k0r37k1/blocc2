<?php

declare(strict_types=1);

namespace Blocc\Core;

/** Statische HTML-Dateien pro URL-Pfad. Dateiname = Hash, daher kein Path-Traversal. Schreiben atomar (AtomicFile). */
final class PageCache
{
    /** @param \Closure(): int|null $clock Uhr (für Tests); Standard time() */
    public function __construct(private readonly string $dir, private readonly ?\Closure $clock = null) {}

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

    /**
     * Zeitpunkt, ab dem der Cache verworfen wird, weil dann ein geplanter Beitrag erscheint. null = keine Marke.
     */
    public function expireAt(?int $timestamp): void
    {
        $file = $this->dir . '/expires.txt';
        if ($timestamp === null) {
            is_file($file) && unlink($file);

            return;
        }
        AtomicFile::write($file, (string) $timestamp);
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
        if ($at !== null && ($this->clock ? ($this->clock)() : time()) >= $at) {
            $this->clear();
            @unlink($file);
        }
    }

    private function file(string $urlPath): string
    {
        return $this->dir . '/' . hash('sha256', $urlPath) . '.html';
    }
}
