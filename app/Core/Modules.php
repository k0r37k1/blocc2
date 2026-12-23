<?php

declare(strict_types=1);

namespace Blocc\Core;

/**
 * Lädt modules/<name>/module.php. Jede Datei gibt eine Funktion zurück, die Hooks anmeldet.
 * Ordner mit _ am Anfang sind abgeschaltet: Ihr Code läuft nie. Ein kaputtes Modul legt das Blog nie lahm.
 */
final class Modules
{
    /** @var array<string, ?string> */
    private array $all = [];
    private string $version = '';

    /**
     * @param string|null $failures Datei für den letzten Fehler je Modul; null = nicht merken
     * @param \Closure(): int|null $clock Uhr (für Tests); Standard time()
     * @param \Closure(string): void|null $log Standard ist das PHP-Log
     */
    public function __construct(
        private readonly string $dir,
        private readonly ?string $failures = null,
        private readonly ?\Closure $clock = null,
        private readonly ?\Closure $log = null,
    ) {}

    public function load(Hooks $hooks): void
    {
        $files = glob($this->dir . '/*/module.php') ?: [];
        sort($files);
        foreach ($files as $file) {
            $name = basename(dirname($file));
            if (str_starts_with($name, '_')) {
                continue;
            }
            $this->version .= $name . filemtime($file);
            $this->all[$name] = null;
            $hooks->module = $name;
            try {
                $register = (static fn() => require $file)();
                if (!is_callable($register)) {
                    throw new \UnexpectedValueException('module.php muss eine Funktion zurückgeben');
                }
                $register($hooks);
            } catch (\Throwable $e) {
                $this->all[$name] = $e->getMessage();
            }
        }
        $hooks->module = '';
    }

    /** @return array<string, ?string> Name => Fehler beim Laden, null = aktiv */
    public function all(): array
    {
        return $this->all;
    }

    /**
     * Für das Dashboard: aktiv, abgeschaltet (Ordner mit _), beim Laden gescheitert (error) oder geladen, aber vor Kurzem im Betrieb gescheitert (failed).
     *
     * @return array<string, array{state: 'active'|'inactive'|'error'|'failed', note: string, time: int}>
     */
    public function overview(): array
    {
        $out = [];
        foreach (glob($this->dir . '/_*/module.php') ?: [] as $file) {
            $name = substr(basename(dirname($file)), 1);
            if ($name !== 'beispiel') { // die mitgelieferte Vorlage
                $out[$name] = ['state' => 'inactive', 'note' => '', 'time' => 0];
            }
        }
        $failures = $this->failures();
        foreach ($this->all as $name => $error) {
            $name = (string) $name; // „123“ wird als Schlüssel zur Zahl
            $failure = $failures[$name] ?? null;
            $out[$name] = match (true) {
                $error !== null => ['state' => 'error', 'note' => $error, 'time' => 0],
                // Neue Fassung der module.php oder eine Woche Ruhe: erledigt.
                $failure !== null && $failure['file'] === $this->changed($name) && $failure['time'] > $this->now() - 7 * 86400
                    => ['state' => 'failed', 'note' => $failure['note'], 'time' => $failure['time']],
                default => ['state' => 'active', 'note' => '', 'time' => 0],
            };
        }
        ksort($out);

        return $out;
    }

    /** Fehler im laufenden Betrieb (von Hooks): ins Log und für das Dashboard merken. Scheitert das Merken, bleibt die Seite trotzdem heil. */
    public function report(string $message, string $module): void
    {
        ($this->log ?? static fn(string $m): bool => error_log($m))("Modul $module: $message");
        if ($this->failures === null || $module === '') {
            return;
        }
        $message = mb_strcut($message, 0, 500);
        try {
            // Lesen und Schreiben unter einer Sperre, sonst verdrängen sich gleichzeitige Fehler zweier Module. Sie endet mit der Methode.
            $lock = fopen("$this->failures.lock", 'c') ?: throw new \RuntimeException('Sperrdatei nicht öffnbar');
            flock($lock, LOCK_EX);
            $all = $this->failures();
            $last = $all[$module] ?? null;
            // Bei jedem Aufruf derselbe Fehler: höchstens einmal pro Minute schreiben.
            if ($last !== null && $last['note'] === $message && $last['time'] > $this->now() - 60 && $last['file'] === $this->changed($module)) {
                return;
            }
            $all[$module] = ['note' => $message, 'time' => $this->now(), 'file' => $this->changed($module)];
            AtomicFile::write($this->failures, json_encode($all, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        } catch (\Throwable) {
        }
    }

    /** @return array<string, array{note: string, time: int, file: int}> */
    private function failures(): array
    {
        $saved = $this->failures !== null && is_file($this->failures) ? json_decode((string) file_get_contents($this->failures), true) : null;

        return is_array($saved) ? $saved : [];
    }

    private function changed(string $name): int
    {
        return (int) @filemtime("$this->dir/$name/module.php");
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }

    /** Ändert sich, sobald ein Modul dazukommt, wegfällt oder seine module.php bearbeitet wird. */
    public function version(): string
    {
        return $this->version;
    }
}
