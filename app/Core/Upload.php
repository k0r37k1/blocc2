<?php

declare(strict_types=1);

namespace Blocc\Core;

/** Macht aus $_FILES eine schlichte Liste. Vom Server abgeschnittene Dateien bleiben mit leerem tmp_name drin, damit sie als Fehler auffallen. */
final class Upload
{
    /**
     * @param array<mixed> $files
     * @param \Closure(string): bool $isUploaded schützt vor untergeschobenen Pfaden
     * @return array<string, array{tmp_name: string, name: string}>
     */
    public static function fromFiles(array $files, \Closure $isUploaded): array
    {
        $out = [];
        foreach ($files as $field => $f) {
            if (!is_array($f) || !is_string($f['tmp_name'] ?? null) || !is_string($f['name'] ?? null) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ($f['error'] !== UPLOAD_ERR_OK) {
                $out[(string) $field] = ['tmp_name' => '', 'name' => $f['name']];
            } elseif ($isUploaded($f['tmp_name'])) {
                $out[(string) $field] = ['tmp_name' => $f['tmp_name'], 'name' => $f['name']];
            }
        }

        return $out;
    }

    public static function failed(): string
    {
        return 'Die Datei kam nicht vollständig an. Der Server nimmt höchstens ' . ini_get('upload_max_filesize') . 'B je Datei an.';
    }
}
