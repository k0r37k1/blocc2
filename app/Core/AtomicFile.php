<?php

declare(strict_types=1);

namespace Blocc\Core;

/** Datei schreiben, ohne dass ein Leser je eine halbe Datei sieht: tmp im Zielordner + chmod + rename. */
final class AtomicFile
{
    public static function write(string $path, string $content, int $mode = 0o644): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0o755, true) && !is_dir($dir)) {
            throw new \RuntimeException("Verzeichnis nicht anlegbar: $dir");
        }
        $tmp = tempnam($dir, '.tmp');
        if ($tmp === false || file_put_contents($tmp, $content) === false || !chmod($tmp, $mode) || !rename($tmp, $path)) {
            if ($tmp !== false) {
                @unlink($tmp);
            }
            throw new \RuntimeException("Datei nicht schreibbar: $path");
        }
    }
}
