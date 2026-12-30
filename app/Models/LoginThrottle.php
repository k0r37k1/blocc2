<?php

declare(strict_types=1);

namespace Blocc\Models;

/**
 * Sperrt einen Schlüssel (z. B. IP) nach zu vielen Fehlversuchen im Zeitfenster. Flat-file mit flock.
 * shortcut: der Schlüssel wird unsalted gehasht (IPv4 ist durchprobierbar); die Datei ist 0600 und enthält nur Einträge der letzten Minuten.
 */
final class LoginThrottle
{
    public function __construct(
        private readonly string $file,
        private readonly int $maxAttempts = 5,
        private readonly int $windowSeconds = 900,
    ) {}

    /** Adresse zum Zählen: bei IPv6 das /64-Netz, denn ein Anschluss hat davon Milliarden Adressen. */
    public static function client(string $ip): string
    {
        $ip = (string) preg_replace('/^::ffff:(?=\d+\.)/i', '', $ip);
        $raw = str_contains($ip, ':') ? inet_pton($ip) : false;

        return $raw === false ? $ip : bin2hex(substr($raw, 0, 8)) . '/64';
    }

    public function isBlocked(string $key, int $now): bool
    {
        $times = $this->read()[$this->id($key)] ?? [];

        return count(array_filter($times, fn(int $t) => $t > $now - $this->windowSeconds)) >= $this->maxAttempts;
    }

    /** Wie viele Schlüssel gerade gesperrt sind. */
    public function blocked(int $now): int
    {
        return count(array_filter($this->read(), fn(array $times): bool => count(array_filter($times, fn(int $t) => $t > $now - $this->windowSeconds)) >= $this->maxAttempts));
    }

    public function recordFailure(string $key, int $now): void
    {
        $this->update($now, function (array $data) use ($key, $now): array {
            $data[$this->id($key)][] = $now;

            return $data;
        });
    }

    public function reset(string $key): void
    {
        $this->update(time(), function (array $data) use ($key): array {
            unset($data[$this->id($key)]);

            return $data;
        });
    }

    /** Wirft Abgelaufenes weg, auch wenn niemand mehr etwas falsch macht. */
    public function prune(int $now): void
    {
        is_file($this->file) && $this->update($now, fn(array $data): array => $data);
    }

    private function id(string $key): string
    {
        return hash('sha256', $key);
    }

    /** @return array<string, list<int>> */
    private function read(): array
    {
        $raw = is_file($this->file) ? file_get_contents($this->file) : false;
        $data = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($data) ? $data : [];
    }

    /** @param \Closure(array<string, list<int>>): array<string, list<int>> $change */
    private function update(int $now, \Closure $change): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir) && !mkdir($dir, 0o700, true) && !is_dir($dir)) {
            throw new \RuntimeException("Verzeichnis nicht anlegbar: $dir");
        }
        $fp = fopen($this->file, 'c+') ?: throw new \RuntimeException('Sperrdatei nicht öffnbar');
        try {
            flock($fp, LOCK_EX);
            $raw = stream_get_contents($fp);
            $data = is_string($raw) && ($decoded = json_decode($raw, true)) && is_array($decoded) ? $decoded : [];
            $data = $change($data);
            $data = array_filter(array_map(
                fn(array $times) => array_values(array_filter($times, fn(int $t) => $t > $now - $this->windowSeconds)),
                $data,
            ));
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string) json_encode($data));
            fflush($fp);
            chmod($this->file, 0o600);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }
}
