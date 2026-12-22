<?php

declare(strict_types=1);

namespace Blocc\Models;

use Blocc\Core\AtomicFile;

/**
 * Eigenes CSS und JavaScript des Betreibers. Liegt als echte Dateien in public/assets, damit der Webserver
 * sie direkt (und gecacht) ausliefert und die strenge Sicherheitsrichtlinie ohne Inline-Code auskommt.
 */
final class CustomCode
{
    private const FILES = ['css' => 'eigen.css', 'js' => 'eigen.js'];
    private const MAX_BYTES = 100_000;

    public function __construct(private readonly string $dir) {}

    public function get(string $kind): string
    {
        $file = $this->file($kind);

        return $file !== null && is_file($file) ? (string) file_get_contents($file) : '';
    }

    /** @return list<string> Fehlertexte, leer = in Ordnung */
    public function check(string $kind, string $code): array
    {
        if ($this->file($kind) === null) {
            return ['Unbekannte Art von Code.'];
        }
        $label = $kind === 'css' ? 'CSS' : 'JavaScript';
        if (strlen($code) > self::MAX_BYTES) {
            return ["$label ist zu lang (höchstens 100 000 Zeichen)."];
        }

        return mb_check_encoding($code, 'UTF-8') ? [] : ["$label enthält ungültige Zeichen."];
    }

    /** @return list<string> Fehlertexte; leer = gespeichert. Leerer Text entfernt die Datei. */
    public function save(string $kind, string $code): array
    {
        $errors = $this->check($kind, $code);
        $file = $this->file($kind);
        if ($errors !== [] || $file === null) {
            return $errors;
        }
        $code = str_replace("\r\n", "\n", $code);
        if (trim($code) === '') {
            is_file($file) && unlink($file);

            return [];
        }
        AtomicFile::write($file, $code);

        return [];
    }

    /** @return array{css: ?string, js: ?string} Adressen mit Versionsangabe, null wenn es nichts gibt */
    public function urls(): array
    {
        $urls = ['css' => null, 'js' => null];
        foreach (self::FILES as $kind => $name) {
            $file = "$this->dir/$name";
            if (is_file($file)) {
                $urls[$kind] = "/assets/$name?v=" . substr((string) md5_file($file), 0, 8);
            }
        }

        return $urls;
    }

    private function file(string $kind): ?string
    {
        return isset(self::FILES[$kind]) ? "$this->dir/" . self::FILES[$kind] : null;
    }
}
