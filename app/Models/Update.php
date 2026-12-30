<?php

declare(strict_types=1);

namespace Blocc\Models;

use Blocc\Core\AtomicFile;
use Blocc\Core\Folder;

/**
 * Spielt blocc2_update.zip ein. Das Paket enthält nur geänderte Dateien; signature.txt nennt dazu den kompletten Zielstand.
 * Was nicht im Paket liegt, muss im Blog schon genau so vorhanden sein und wird übernommen, damit nie Versionen gemischt werden.
 * Programmordner werden als Ganzes getauscht, einzelne Dateien ersetzt. Alles Persönliche
 * (content/, storage/, Uploads, config/local.php, eigene Module, Themes und eigen.css/js) darf im Paket gar nicht vorkommen.
 * Eingespielt wird nur, was mit dem geheimen Schlüssel des Projekts unterschrieben ist (signature.txt, erzeugt von bin/sign-update).
 * Der alte Stand liegt danach in storage/update/old; scheitert der Tausch mittendrin, wird er sofort zurückgeholt.
 */
final class Update
{
    /** Gegenstück zum geheimen Schlüssel in ~/.config/blocc2/signing.key (Ed25519). */
    public const PUBLIC_KEY = 'WAydUyoYT7LYoPdMeuJz0vYVeWOjF79GKkbM1EJP4Pc=';
    private const FORGED = 'Das Paket ist nicht echt oder wurde verändert. Es wurde nichts eingespielt. Lade blocc2_update.zip neu herunter.';
    private const SIGNATURE = 'signature.txt';
    public const FOLDERS = ['app', 'vendor', 'themes/classic'];
    private const FILES = '#^(version\.json|LIESMICH\.txt|LICENSE(-THIRD-PARTY\.txt)?|composer\.(json|lock)|config/(site\.php|local\.php\.example)|public/(index\.php|favicon\.svg)|public/assets/(?!eigen\.)[a-z0-9-]+\.(js|css|svg))\z#';
    private const REQUIRED = ['version.json', 'public/index.php', 'app/Core/Kernel.php', 'vendor/autoload.php'];
    /** Hier stört es nicht, wenn jemand sie gelöscht oder geändert hat. */
    public const OPTIONAL = ['LIESMICH.txt', 'LICENSE', 'LICENSE-THIRD-PARTY.txt', 'composer.json', 'composer.lock', 'config/local.php.example'];
    private const MAX_BYTES = 200_000_000;

    public function __construct(private readonly string $root, private readonly string $publicKey = self::PUBLIC_KEY) {}

    public function version(): string
    {
        return self::parse((string) @file_get_contents($this->root . '/version.json'))['version'] ?? '?';
    }

    /** Im Entwicklungsordner würde ein Update Tests, Werkzeuge und CSS-Quellen zerstören. */
    public function isDevelopment(): bool
    {
        return is_dir($this->root . '/tests');
    }

    /**
     * Unterschrieben wird diese Liste aller Dateien samt Prüfsummen: Fehlt, ändert oder ergänzt jemand etwas, passt die Signatur nicht mehr.
     *
     * @param array<string, string> $hashes Dateiname => SHA-256
     */
    public static function manifest(array $hashes): string
    {
        ksort($hashes, SORT_STRING);

        return implode('', array_map(fn(string $name, string $hash) => "$hash  $name\n", array_keys($hashes), $hashes));
    }

    /** @return list<string> Ordner, in die PHP nicht schreiben darf, obwohl Blog und Update es brauchen; „.“ ist der Hauptordner */
    public function unwritable(): array
    {
        $needed = ['.', ...self::FOLDERS, 'config', 'content', 'public', 'public/assets', 'public/uploads', 'storage', 'themes'];

        return array_values(array_filter($needed, fn(string $path) => file_exists("$this->root/$path") && !is_writable("$this->root/$path")));
    }

    /** Prüft das Paket, ohne etwas zu ändern. @return string Version des Pakets */
    public function check(string $zipFile): string
    {
        $zip = self::open($zipFile);
        try {
            return $this->inspect($zip)[1];
        } finally {
            $zip->close();
        }
    }

    private static function open(string $zipFile): \ZipArchive
    {
        $zip = new \ZipArchive();
        if (!is_file($zipFile) || $zip->open($zipFile) !== true) {
            throw new \InvalidArgumentException('Das ist keine gültige ZIP-Datei.');
        }

        return $zip;
    }

    /** @return string die neue Version */
    public function apply(string $zipFile): string
    {
        if ($this->isDevelopment()) {
            throw new \InvalidArgumentException('Der Entwicklungsordner wird nicht über ein Update aktualisiert.');
        }
        $locked = $this->unwritable();
        if ($locked !== []) {
            throw new \InvalidArgumentException('PHP darf in diese Ordner nicht schreiben: ' . implode(', ', $locked) . '. Ändere die Rechte beim Webhoster oder kopiere das Update per FTP (siehe LIESMICH.txt).');
        }
        is_dir($this->root . '/storage') || mkdir($this->root . '/storage', 0o755);
        $lock = fopen($this->root . '/storage/update.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new \InvalidArgumentException('Es läuft gerade schon ein Update. Bitte kurz warten.');
        }
        $zip = self::open($zipFile);
        ignore_user_abort(true);
        set_time_limit(300);
        $work = $this->root . '/storage/update';
        try {
            [$names, $version, $target] = $this->inspect($zip);
            $kept = array_diff_key($target, array_flip([...$names, ...self::OPTIONAL]));
            $this->assertInstalled($kept);
            Folder::remove($work);
            foreach ([...$names, ...array_keys($kept)] as $name) {
                $bytes = isset($kept[$name]) ? file_get_contents("$this->root/$name") : $zip->getFromName($name);
                if ($bytes === false) {
                    throw new \InvalidArgumentException("Die Datei $name lässt sich nicht lesen. Es wurde nichts eingespielt.");
                }
                AtomicFile::write("$work/new/$name", $bytes);
            }
        } finally {
            $zip->close();
        }
        $this->swap([...self::FOLDERS, ...array_values(array_filter($names, fn(string $n) => preg_match(self::FILES, $n) === 1))], $work);
        Folder::remove("$work/new");
        Folder::remove($this->root . '/storage/cache'); // übersetzte Templates und Seiten des alten Stands
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }

        return $version;
    }

    /** @param array<string, string> $kept Dateien, die das Paket nicht mitbringt, weil sie sich nicht geändert haben */
    private function assertInstalled(array $kept): void
    {
        $wrong = array_keys(array_filter($kept, fn(string $hash, string $name) => @hash_file('sha256', "$this->root/$name") !== $hash, ARRAY_FILTER_USE_BOTH));
        if ($wrong !== []) {
            $more = count($wrong) > 3 ? ' und ' . (count($wrong) - 3) . ' weitere' : '';
            throw new \InvalidArgumentException('Das Update passt nicht zu deinem Stand (Version ' . $this->version() . '). Es wurde nichts eingespielt. Abweichend: ' . implode(', ', array_slice($wrong, 0, 3)) . "$more. Entweder fehlt eine Version dazwischen, dann spiele die Updates der Reihe nach ein. Oder Dateien wurden von Hand geändert, dann hole sie aus blocc2_full.zip deiner Version zurück.");
        }
    }

    /** @return array{0: list<string>, 1: string, 2: array<string, string>} [Dateien im Paket, neue Version, Zielstand als Name => SHA-256] */
    private function inspect(\ZipArchive $zip): array
    {
        $names = [];
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $total += (int) ($zip->statIndex($i)['size'] ?? 0);
            if (str_ends_with($name, '/')) {
                continue;
            }
            if ($name === self::SIGNATURE) {
                continue;
            }
            if (!self::allowed($name)) {
                throw new \InvalidArgumentException("Das ist kein Update-Paket von Blocc 2 (unerwartete Datei: $name). Bitte blocc2_update.zip nehmen.");
            }
            $names[] = $name;
        }
        if ($total > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Das Update-Paket ist unvollständig oder beschädigt.');
        }
        $target = $this->verify($zip, $names);
        $missing = array_diff(self::REQUIRED, array_keys($target));
        foreach (self::FOLDERS as $folder) {
            if (array_filter(array_keys($target), fn(string $n) => str_starts_with($n, "$folder/")) === []) {
                $missing[] = $folder;
            }
        }
        if ($missing !== [] || !in_array('version.json', $names, true)) {
            throw new \InvalidArgumentException('Das Update-Paket ist unvollständig oder beschädigt.');
        }
        $info = self::parse((string) $zip->getFromName('version.json'));
        if ($info === null) {
            throw new \InvalidArgumentException('Das Update-Paket ist unvollständig oder beschädigt.');
        }
        if (version_compare($info['version'], $this->version(), '<')) {
            throw new \InvalidArgumentException("Das Paket (Version {$info['version']}) ist älter als die installierte Version {$this->version()}.");
        }
        if (version_compare(PHP_VERSION, $info['php'], '<')) {
            throw new \InvalidArgumentException("Diese Version braucht PHP {$info['php']}, auf dem Server läuft " . PHP_VERSION . '.');
        }

        return [$names, $info['version'], $target];
    }

    /**
     * @param list<string> $names
     * @return array<string, string> der unterschriebene Zielstand: Dateiname => SHA-256
     */
    private function verify(\ZipArchive $zip, array $names): array
    {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            throw new \InvalidArgumentException('Auf dem Server fehlt die PHP-Erweiterung sodium, die Echtheit lässt sich nicht prüfen. Schalte sie beim Webhoster ein oder kopiere das Update per FTP.');
        }
        $target = self::signed((string) $zip->getFromName(self::SIGNATURE), $this->publicKey) ?? throw new \InvalidArgumentException(self::FORGED);
        foreach ($names as $name) {
            if (!hash_equals($target[$name] ?? '', hash('sha256', (string) $zip->getFromName($name)))) {
                throw new \InvalidArgumentException(self::FORGED);
            }
        }

        return $target;
    }

    /**
     * Liest eine unterschriebene Dateiliste (erste Zeile Signatur, danach je Zeile Prüfsumme und Name).
     *
     * @return array<string, string>|null Dateiname => SHA-256; null = nicht echt
     */
    public static function signed(string $text, string $publicKey = self::PUBLIC_KEY): ?array
    {
        [$signature, $manifest] = explode("\n", $text, 2) + ['', ''];
        $signature = base64_decode($signature, true);
        $key = (string) base64_decode($publicKey, true);
        if (!function_exists('sodium_crypto_sign_verify_detached') || !is_string($signature) || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || !sodium_crypto_sign_verify_detached($signature, $manifest, $key)) {
            return null;
        }
        $target = [];
        foreach (explode("\n", trim($manifest)) as $line) {
            [$hash, $name] = explode('  ', $line, 2) + ['', ''];
            if (!self::allowed($name)) {
                return null;
            }
            $target[$name] = $hash;
        }

        return $target;
    }

    private static function allowed(string $name): bool
    {
        if (preg_match('#(^|/)\.\.?(/|\z)|[\\\\\x00-\x1f]|^/#', $name) === 1) {
            return false;
        }

        return preg_match(self::FILES, $name) === 1 || array_any(self::FOLDERS, fn(string $folder) => str_starts_with($name, "$folder/"));
    }

    /** @param list<string> $paths */
    private function swap(array $paths, string $work): void
    {
        $done = [];
        try {
            foreach ($paths as $path) {
                $live = "$this->root/$path";
                $hadOld = file_exists($live);
                self::move($hadOld ? $live : null, "$work/old/$path");
                $done[] = [$path, $hadOld];
                self::move("$work/new/$path", $live);
            }
        } catch (\RuntimeException $e) {
            foreach (array_reverse($done) as [$path, $hadOld]) {
                Folder::remove("$this->root/$path");
                self::move($hadOld ? "$work/old/$path" : null, "$this->root/$path");
            }
            throw new \RuntimeException('Das Update ist abgebrochen, der alte Stand ist wiederhergestellt. Grund: ' . $e->getMessage(), previous: $e);
        }
    }

    private static function move(?string $from, string $to): void
    {
        if ($from === null) {
            return;
        }
        is_dir(dirname($to)) || @mkdir(dirname($to), 0o755, true);
        if (!@rename($from, $to)) {
            throw new \RuntimeException(basename($to) . ' lässt sich nicht ersetzen (Schreibrechte?).');
        }
    }

    /** @return array{version: string, php: string}|null */
    private static function parse(string $json): ?array
    {
        $data = json_decode($json, true);

        return is_array($data) && is_string($data['version'] ?? null) && is_string($data['php'] ?? null) ? ['version' => $data['version'], 'php' => $data['php']] : null;
    }
}
