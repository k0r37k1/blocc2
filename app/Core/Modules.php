<?php declare(strict_types=1);

namespace Blocc\Core;

/**
 * Lädt modules/<name>/module.php. Jede Datei gibt eine Funktion zurück, die Hooks anmeldet.
 * Ordner mit _ am Anfang sind Vorlagen und werden ignoriert. Ein kaputtes Modul legt das Blog nie lahm.
 */
final class Modules
{
    /** @var list<string> */
    private array $loaded = [];
    /** @var list<string> */
    private array $errors = [];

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
            try {
                $register = (static fn () => require $file)();
                if (!is_callable($register)) {
                    throw new \UnexpectedValueException('module.php muss eine Funktion zurückgeben');
                }
                $register($hooks);
                $this->loaded[] = $name;
            } catch (\Throwable $e) {
                $this->errors[] = "Modul $name: {$e->getMessage()}";
            }
        }
    }

    /** @return list<string> */
    public function loaded(): array
    {
        return $this->loaded;
    }

    /** @return list<string> */
    public function errors(): array
    {
        return $this->errors;
    }
}
