<?php

declare(strict_types=1);

namespace Blocc\Models;

use Blocc\Core\AtomicFile;
use Blocc\Core\Folder;
use Blocc\Core\JsonFile;

/**
 * Findet veränderte, fehlende und fremde Dateien. Drei Regeln:
 *  - Programmdateien müssen zur unterschriebenen Liste app/dateien.txt passen (von bin/sign-update, steckt in jedem Paket).
 *  - Eigene Dateien (Module, Themes, Serverregeln, config/local.php, Custom Code) werden mit dem Stand verglichen, den der Betreiber zuletzt bestätigt hat; der erste Lauf gilt als bestätigt.
 *  - Ausführbare Dateien haben in Inhalten, Uploads und storage/ nichts zu suchen.
 * Grenze: Wer schon beliebigen Code ausführen kann, kann auch diese Prüfung ändern. Sie findet, was ohne diese Mühe hinterlassen wurde.
 *
 * @phpstan-type Finding array{id: string, path: string, status: 'changed'|'missing'|'foreign', hash: string, program: bool, time: int}
 */
final class Integrity
{
    public const LIST = 'app/dateien.txt';
    private const OWN = '#^(\.htaccess|\.user\.ini|composer\.phar|public/(\.htaccess|\.user\.ini|uploads/\.htaccess|assets/eigen\.(css|js))|(config|content|storage)/\.htaccess|config/local\.php|modules/.+|themes/(?!classic/).+)\z#';
    private const EXECUTABLE = '#\.(php\d?|phtml|pht|phps|phar|cgi|pl|py|sh|aspx?|jsp)(\.|\z)|(^|/)\.(htaccess|user\.ini)\z#i';
    /** Gehören zum Programm, auch wenn die Liste fehlt. */
    private const ENTRY = ['public/index.php', 'config/site.php'];
    private const JUNK = '#(^|/)(\.DS_Store|\._[^/]*|Thumbs\.db)\z#';

    private readonly JsonFile $known;

    public function __construct(private readonly string $root, private readonly string $publicKey = Update::PUBLIC_KEY)
    {
        $this->known = new JsonFile($root . '/storage/security/files.json');
    }

    /** @return list<Finding> */
    public function check(): array
    {
        if (is_dir($this->root . '/tests') || $this->updating()) {
            return []; // Entwicklungsordner, oder ein Update tauscht gerade Dateien aus
        }
        $list = $this->program();
        $found = $list === null ? [self::LIST => $this->hash(self::LIST) === '' ? 'missing' : 'changed'] : $this->compare($list);
        if ($found === [] && $list !== null) {
            $this->keepOriginals($list);
        }
        $own = $this->own();
        if (!is_file($this->root . '/storage/security/files.json')) {
            $this->known->update(fn(): array => $own);
        }
        $known = $this->known->read();
        foreach ($own + array_filter($known, fn(string $path): bool => preg_match(self::OWN, $path) === 1, ARRAY_FILTER_USE_KEY) as $path => $_) {
            $now = $own[$path] ?? '';
            $before = $known[$path] ?? '';
            if ($now !== $before) {
                $found[$path] = $before === '' ? 'foreign' : ($now === '' ? 'missing' : 'changed');
            }
        }
        foreach ($this->executables() as $path) {
            isset($list[$path]) || in_array($path, self::ENTRY, true) || $found[$path] = 'foreign';
        }
        $out = [];
        foreach ($found as $path => $status) {
            $hash = $this->hash($path);
            if ($path === self::LIST || ($known[$path] ?? null) !== $hash) { // die Liste selbst lässt sich nicht bestätigen, sonst wäre die Prüfung stumm
                $out[] = ['id' => substr(hash('sha256', "$path|$status|$hash"), 0, 16), 'path' => $path, 'status' => $status, 'hash' => $hash, 'program' => isset($list[$path]), 'time' => (int) @filemtime("$this->root/$path")];
            }
        }

        return $out;
    }

    /** @param list<string> $ids Funde, die in Ordnung sind; gilt nur für genau diesen Inhalt */
    public function confirm(array $ids): void
    {
        $ok = array_column(array_filter($this->check(), fn(array $f): bool => in_array($f['id'], $ids, true)), 'hash', 'path');
        $ok === [] || $this->known->update(fn(array $known): array => $ok + $known);
    }

    /** @param list<string> $paths eigene Dateien, die gerade das Dashboard selbst geändert hat */
    public function trust(array $paths): void
    {
        if (is_file($this->root . '/storage/security/files.json')) {
            $this->known->update(fn(array $known): array => array_combine($paths, array_map($this->hash(...), $paths)) + $known);
        }
    }

    /** Holt eine Programmdatei aus der beiseitegelegten Kopie zurück; sie muss zur unterschriebenen Liste passen. */
    public function restore(string $id): void
    {
        $path = $this->finding($id)['path'];
        $bytes = $this->original($path) ?? throw new \InvalidArgumentException("Für $path gibt es kein geprüftes Original. Hole die Datei aus blocc2_full.zip deiner Version.");
        AtomicFile::write("$this->root/$path", $bytes);
        $this->forget();
    }

    /** Übersetzte Templates und fertige Seiten können noch vom veränderten Stand stammen. */
    private function forget(): void
    {
        Folder::remove($this->root . '/storage/cache');
        function_exists('opcache_reset') && @opcache_reset();
    }

    /** Verschiebt eine fremde Datei dorthin, wo sie niemand mehr aufrufen kann. Gelöscht wird nichts. */
    public function quarantine(string $id): void
    {
        $finding = $this->finding($id);
        if ($finding['status'] !== 'foreign') {
            throw new \InvalidArgumentException('In Quarantäne kommen nur fremde Dateien.');
        }
        $dir = $this->root . '/storage/security/quarantine';
        is_dir($dir) || mkdir($dir, 0o700, true);
        $target = $dir . '/' . date('Ymd-His') . '-' . substr($id, 0, 6) . '-' . substr((string) preg_replace('/[^A-Za-z0-9-]+/', '_', $finding['path']), -80) . '.txt';
        if (!@rename("$this->root/{$finding['path']}", $target)) {
            throw new \InvalidArgumentException("{$finding['path']} lässt sich nicht verschieben (Schreibrechte?).");
        }
        @chmod($target, 0o600);
        $this->forget();
    }

    /** @return list<array{'='|'-'|'+', string}> Unterschied zum Original; leer, wenn es keines gibt */
    public function diff(string $path): array
    {
        $old = $this->original($path);
        if ($old === null || !is_file("$this->root/$path")) {
            return [];
        }
        $a = explode("\n", rtrim($old, "\n"));
        $b = explode("\n", rtrim((string) file_get_contents("$this->root/$path"), "\n"));
        // shortcut: ein Block vom ersten bis zum letzten Unterschied; bei mehreren weit entfernten Änderungen steht Gleiches dazwischen doppelt da.
        $start = 0;
        while (isset($a[$start], $b[$start]) && $a[$start] === $b[$start]) {
            $start++;
        }
        $end = 0;
        while ($end < min(count($a), count($b)) - $start && $a[count($a) - 1 - $end] === $b[count($b) - 1 - $end]) {
            $end++;
        }

        $out = [];
        foreach ([
            ['=', array_slice($a, max(0, $start - 3), min(3, $start))],
            ['-', array_slice($a, $start, count($a) - $start - $end)],
            ['+', array_slice($b, $start, count($b) - $start - $end)],
            ['=', array_slice($a, count($a) - $end, min(3, $end))],
        ] as [$sign, $lines]) {
            foreach (array_slice($lines, 0, 100) as $line) {
                $out[] = [$sign, mb_strcut(mb_scrub($line), 0, 200)];
            }
        }

        return $out;
    }

    /** @return Finding */
    private function finding(string $id): array
    {
        return array_find($this->check(), fn(array $f): bool => $f['id'] === $id) ?? throw new \InvalidArgumentException('Diesen Fund gibt es nicht mehr. Bitte die Seite neu laden.');
    }

    /** @return array<string, string>|null */
    private function program(): ?array
    {
        $file = $this->root . '/' . self::LIST;

        return is_file($file) ? Update::signed((string) file_get_contents($file), $this->publicKey) : null;
    }

    /**
     * @param array<string, string> $list
     * @return array<string, 'changed'|'missing'|'foreign'>
     */
    private function compare(array $list): array
    {
        $found = [];
        foreach (array_diff_key($list, array_flip(Update::OPTIONAL)) as $path => $hash) {
            $now = $this->hash($path);
            $now === $hash || $found[$path] = $now === '' ? 'missing' : 'changed';
        }
        foreach (Update::FOLDERS as $folder) {
            foreach ($this->files($folder) as $path) {
                isset($list[$path]) || $path === self::LIST || (basename($path) === '.htaccess' && file_get_contents("$this->root/$path") === Security::DENY) || $found[$path] = 'foreign';
            }
        }

        return $found;
    }

    /** @return array<string, string> eigene Dateien => SHA-256 */
    private function own(): array
    {
        $paths = ['.htaccess', '.user.ini', 'composer.phar', 'public/.htaccess', 'public/.user.ini', 'public/uploads/.htaccess', 'public/assets/eigen.css', 'public/assets/eigen.js',
            'config/.htaccess', 'content/.htaccess', 'storage/.htaccess', 'config/local.php', ...$this->files('modules'), ...array_filter($this->files('themes'), fn(string $p): bool => !str_starts_with($p, 'themes/classic/'))];

        return array_filter(array_combine($paths, array_map($this->hash(...), $paths)), fn(string $hash): bool => $hash !== '');
    }

    /** @return list<string> */
    private function executables(): array
    {
        $root = array_map(basename(...), array_filter([...glob($this->root . '/*') ?: [], ...glob($this->root . '/.[!.]*') ?: []], is_file(...)));
        $all = [...$root, ...$this->files('public'), ...$this->files('config'), ...$this->files('content'), ...$this->files('storage', ['cache', 'update'])];

        return array_values(array_filter($all, fn(string $p): bool => preg_match(self::EXECUTABLE, $p) === 1 && preg_match(self::OWN, $p) !== 1));
    }

    /**
     * @param list<string> $skip Unterordner, die nicht zählen
     * @return list<string> Pfade ab dem Hauptordner; symbolische Links werden nicht verfolgt
     */
    private function files(string $folder, array $skip = []): array
    {
        $dir = "$this->root/$folder";
        if (!is_dir($dir) || is_link($dir)) {
            return [];
        }
        $filter = new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            fn(\SplFileInfo $f): bool => !($f->isDir() && in_array(substr($f->getPathname(), strlen($dir) + 1), $skip, true)),
        );
        $out = [];
        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator($filter, \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD) as $file) {
            $path = substr($file->getPathname(), strlen($this->root) + 1);
            $file->isDir() || preg_match(self::JUNK, $path) === 1 || $out[] = $path;
        }

        return $out;
    }

    private function hash(string $path): string
    {
        return is_file("$this->root/$path") ? (string) @hash_file('sha256', "$this->root/$path") : '';
    }

    /** @param array<string, string> $list */
    private function keepOriginals(array $list): void
    {
        $file = $this->root . '/storage/security/original.zip';
        $stamp = $this->hash(self::LIST);
        $zip = new \ZipArchive();
        if (is_file($file) && $zip->open($file, \ZipArchive::RDONLY) === true) {
            $same = $zip->getArchiveComment() === $stamp;
            $zip->close();
            if ($same) {
                return;
            }
        }
        is_dir(dirname($file)) || mkdir(dirname($file), 0o700, true);
        $tmp = "$file.neu";
        if ($zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return;
        }
        foreach (array_keys($list) as $path) {
            is_file("$this->root/$path") && $zip->addFile("$this->root/$path", $path);
        }
        $zip->setArchiveComment($stamp);
        @$zip->close() && rename($tmp, $file);
    }

    private function original(string $path): ?string
    {
        $hash = $this->program()[$path] ?? null;
        $zip = new \ZipArchive();
        if ($hash === null || !is_file($this->root . '/storage/security/original.zip') || $zip->open($this->root . '/storage/security/original.zip', \ZipArchive::RDONLY) !== true) {
            return null;
        }
        $bytes = $zip->getFromName($path);
        $zip->close();

        return is_string($bytes) && hash_equals($hash, hash('sha256', $bytes)) ? $bytes : null;
    }

    private function updating(): bool
    {
        $file = $this->root . '/storage/update.lock';
        $lock = is_file($file) ? fopen($file, 'r') : false;
        if ($lock === false) {
            return false;
        }
        $free = flock($lock, LOCK_SH | LOCK_NB);
        fclose($lock);

        return !$free;
    }
}
