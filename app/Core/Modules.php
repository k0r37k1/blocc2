<?php

declare(strict_types=1);

namespace Blocc\Core;

/**
 * Lädt modules/<name>/module.php. Jede Datei gibt eine Funktion zurück, die Hooks anmeldet.
 * Ordner mit _ am Anfang sind Vorlagen und werden ignoriert. Ein kaputtes Modul legt das Blog nie lahm.
 */
final class Modules
{
    /** @var array<string, ?string> */
    private array $all = [];
    private string $version = '';

    public function __construct(private readonly string $dir) {}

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
    }

    /** @return array<string, ?string> Name => Fehler beim Laden, null = aktiv */
    public function all(): array
    {
        return $this->all;
    }

    /** Ändert sich, sobald ein Modul dazukommt, wegfällt oder seine module.php bearbeitet wird. */
    public function version(): string
    {
        return $this->version;
    }
}
