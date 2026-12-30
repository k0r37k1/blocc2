<?php

declare(strict_types=1);

namespace Blocc\Core;

/** Kleine private Datendatei (0600). Ändern heißt lesen und schreiben unter einer Sperre, damit gleichzeitige Anfragen sich nichts überschreiben. */
final class JsonFile
{
    public function __construct(private readonly string $path) {}

    /** @return array<mixed> leer, wenn es die Datei nicht gibt oder sie kaputt ist */
    public function read(): array
    {
        $data = is_file($this->path) ? json_decode((string) file_get_contents($this->path), true) : null;

        return is_array($data) ? $data : [];
    }

    /** @param \Closure(array<mixed>): array<mixed> $change */
    public function update(\Closure $change): void
    {
        $dir = dirname($this->path);
        is_dir($dir) || mkdir($dir, 0o700, true) || is_dir($dir) || throw new \RuntimeException("Verzeichnis nicht anlegbar: $dir");
        $lock = fopen("$this->path.lock", 'c') ?: throw new \RuntimeException('Sperrdatei nicht öffnbar');
        flock($lock, LOCK_EX);
        try {
            AtomicFile::write($this->path, json_encode($change($this->read()), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 0o600);
        } finally {
            fclose($lock);
        }
    }
}
