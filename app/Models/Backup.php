<?php

declare(strict_types=1);

namespace Blocc\Models;

use Blocc\Core\AtomicFile;

/** Sicherung als ZIP: alle Beiträge, Seiten, Einstellungen und Bilder. Alles liegt als Datei vor, also reicht das für einen Umzug. */
final class Backup
{
    /** @param array<string, string> $sources Pfad im ZIP => Ordner oder Datei auf dem Server; Fehlendes wird übersprungen */
    public function __construct(private readonly array $sources) {}

    /** @return string Pfad einer temporären ZIP-Datei; der Aufrufer löscht sie */
    public function create(): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'blocc2-zip');
        if ($tmp === false) {
            throw new \RuntimeException('Keine temporäre Datei möglich.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            @unlink($tmp);
            throw new \RuntimeException('ZIP lässt sich nicht anlegen.');
        }
        foreach ($this->sources as $prefix => $path) {
            if (is_file($path)) {
                self::add($zip, $path, $prefix);
            } elseif (is_dir($path)) {
                $this->addFolder($zip, $path, $prefix);
            }
        }
        $empty = $zip->numFiles === 0;
        // Volle Platte oder unlesbare Datei: lieber ein Fehler als ein Backup, dem etwas fehlt.
        if (!@$zip->close() && !$empty) {
            @unlink($tmp);
            throw new \RuntimeException('Das Backup ließ sich nicht anlegen: ' . $zip->getStatusString());
        }
        if ($empty) {
            file_put_contents($tmp, "PK\x05\x06" . str_repeat("\0", 18)); // ZipArchive schreibt ohne Einträge gar keine Datei
        }
        chmod($tmp, 0o600); // der Temp-Ordner ist auf Shared Hosting nicht immer privat

        return $tmp;
    }

    /**
     * Spielt eine Sicherung zurück: Dateien werden an ihren Platz geschrieben und überschreiben Vorhandenes; nichts wird gelöscht.
     * Eingespielt wird nur, was unter einem bekannten Pfad liegt und die Endung md, json, webp, css oder js trägt. Alles andere
     * (Pfade mit „..“, Programmdateien, Punktdateien, Bilder, die keine sind) wird übersprungen, damit eine fremde ZIP nichts ausführbares ablegen kann.
     *
     * @return array{restored: int, skipped: int}
     */
    public function restore(string $zipFile, int $maxBytes = 300_000_000): array
    {
        $zip = new \ZipArchive();
        if (!is_file($zipFile) || $zip->open($zipFile) !== true) {
            throw new \InvalidArgumentException('Das ist keine gültige ZIP-Datei.');
        }
        try {
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $total += (int) ($zip->statIndex($i)['size'] ?? 0);
            }
            if ($total > $maxBytes) {
                throw new \InvalidArgumentException(sprintf('Das Backup ist entpackt größer als %d MB.', intdiv($maxBytes, 1_000_000)));
            }
            // Erst alles prüfen, dann schreiben: Eine beschädigte ZIP darf keine Beiträge überschreiben.
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $bytes = @$zip->getFromIndex($i);
                if ($stat === false || $bytes === false || strlen($bytes) !== $stat['size'] || crc32($bytes) !== $stat['crc']) {
                    throw new \InvalidArgumentException('Das Backup ist beschädigt, es wurde nichts wiederhergestellt.');
                }
            }
            $restored = 0;
            $skipped = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (str_ends_with($name, '/')) {
                    continue;
                }
                $target = $this->target($name);
                $bytes = ''; // erst freigeben, dann lesen: Sonst liegen zwei große Dateien zugleich im Speicher
                $bytes = $target === null ? '' : (string) $zip->getFromIndex($i);
                if ($target === null || (str_ends_with(strtolower($name), '.webp') && preg_match('/^RIFF.{4}WEBP/s', $bytes) !== 1)) {
                    $skipped++;
                    continue;
                }
                AtomicFile::write($target, $bytes);
                $restored++;
            }
        } finally {
            $zip->close();
        }

        return ['restored' => $restored, 'skipped' => $skipped];
    }

    private static function add(\ZipArchive $zip, string $path, string $name): void
    {
        if (!is_readable($path) || !$zip->addFile($path, $name)) {
            throw new \RuntimeException("Das Backup ließ sich nicht anlegen: $name ist nicht lesbar.");
        }
    }

    private function target(string $name): ?string
    {
        if ($name === '' || str_contains($name, "\0") || str_contains($name, '\\') || str_starts_with($name, '/') || preg_match('#(^|/)\.\.?(/|$)#', $name) === 1) {
            return null;
        }
        // Doppelte Endung wie x.php.webp: Manche Server führen auch das als Programm aus.
        if (preg_match('/\.(php\d?|phtml|pht|phps|phar|cgi|pl|py|sh|shtml|aspx?|jsp|html?)\./i', basename($name)) === 1) {
            return null;
        }
        if (str_starts_with(basename($name), '.') || !in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['md', 'json', 'webp', 'css', 'js'], true)) {
            return null;
        }
        foreach ($this->sources as $prefix => $path) {
            if ($name === $prefix) {
                return $path;
            }
            if (str_starts_with($name, $prefix . '/')) {
                return $path . substr($name, strlen($prefix));
            }
        }

        return null;
    }

    private function addFolder(\ZipArchive $zip, string $dir, string $prefix): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            if ($file->isFile() && !str_starts_with($file->getFilename(), '.')) {
                self::add($zip, $file->getPathname(), $prefix . substr($file->getPathname(), strlen($dir)));
            }
        }
    }
}
