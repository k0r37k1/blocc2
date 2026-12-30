<?php

declare(strict_types=1);

namespace Blocc\Core;

/**
 * Die Erweiterungsstellen für Module: Filter, die einen Text (HTML) durchreichen. Bewusst wenige und fest benannt:
 *  - head       HTML für den <head> (nur <meta>, <link>, <script src>; die Sicherheitsrichtlinie verbietet Inline-Skripte)
 *  - footer     HTML am Ende der Fußzeile
 *  - post_html  gerendertes HTML eines Beitrags; zweites Argument ist der Slug
 *  - post_after HTML unter dem Beitrag (vor den verwandten Beiträgen); zweites Argument ist der Slug
 *  - sidebar    HTML am Ende der Seitenleiste
 * Dazu Ereignisse (kein Rückgabewert, jede Erweiterung bekommt sie, auch wenn eine andere scheitert):
 *  - post_saved   ein Beitrag wurde im Admin gespeichert; Argument ist der Post (auch Entwürfe: selbst prüfen)
 *  - post_moved   ein Beitrag hat eine neue Adresse; Argumente sind alter und neuer Slug (danach folgt post_deleted für den alten)
 *  - post_deleted ein Beitrag ist weg (gelöscht oder umgezogen); Argument ist der Slug
 * und eigene Adressen über route(), abgeschickte Formulare über form(), eine Seite im Dashboard über addPage(). Module sind vertrauenswürdiger PHP-Code des Betreibers: ihr HTML wird nicht maskiert. Wirft eine Erweiterung oder liefert sie keinen Text, wird sie übersprungen und ins Log geschrieben.
 */
final class Hooks
{
    private const FILTERS = ['head', 'footer', 'post_html', 'post_after', 'sidebar'];
    private const EVENTS = ['post_saved', 'post_moved', 'post_deleted'];

    /** Das Modul, das gerade lädt; seine Anmeldungen merken sich den Namen, damit ein Fehler später zuzuordnen ist. */
    public string $module = '';
    /** @var array<string, list<array{string, callable}>> */
    private array $handlers = [];
    /** @var array<string, array{string, callable}> */
    private array $routes = [];
    /** @var array<string, array{string, callable(Request): Response}> */
    private array $forms = [];
    /** @var array<string, array{module: string, label: string, icon: string, handler: callable(Request, string): (string|Response), count: (callable(): int)|null}> */
    private array $pages = [];

    /** @param \Closure(string, string, \Throwable): void|null $report nimmt Fehlermeldung, Modulname und den Fehler selbst entgegen; ohne Angabe geht es ins PHP-Log */
    public function __construct(private readonly ?\Closure $report = null) {}

    public function on(string $event, callable $handler): void
    {
        if (!in_array($event, [...self::FILTERS, ...self::EVENTS], true)) {
            throw new \InvalidArgumentException("Unbekannte Erweiterungsstelle \"$event\" (erlaubt: " . implode(', ', [...self::FILTERS, ...self::EVENTS]) . ')');
        }
        $this->handlers[$event][] = [$this->module, $handler];
    }

    /** Eine fehlerhafte Erweiterung wird übersprungen und gemeldet; sie darf nie die Seite für alle Besucher kaputtmachen. */
    public function apply(string $event, string $value, mixed ...$context): string
    {
        foreach ($this->handlers[$event] ?? [] as [$module, $handler]) {
            try {
                $result = $handler($value, ...$context);
                if (!is_string($result)) {
                    throw new \UnexpectedValueException('muss einen Text zurückgeben');
                }
                $value = $result;
            } catch (\Throwable $e) {
                $this->fail($module, $event, $e);
            }
        }

        return $value;
    }

    /** Meldet ein Ereignis an alle Erweiterungen; eine fehlerhafte wird gemeldet, die übrigen laufen trotzdem. */
    public function emit(string $event, mixed ...$context): void
    {
        foreach ($this->handlers[$event] ?? [] as [$module, $handler]) {
            try {
                $handler(...$context);
            } catch (\Throwable $e) {
                $this->fail($module, $event, $e);
            }
        }
    }

    /**
     * Eigene Adresse (z. B. /llms.txt): der Handler gibt eine Response zurück. Eingebaute Adressen, Beiträge und Seiten gehen vor;
     * /admin bleibt dem Admin vorbehalten.
     *
     * @param callable(): Response $handler
     */
    public function route(string $path, callable $handler): void
    {
        $this->routes[self::address($path)] = [$this->module, $handler];
    }

    /**
     * Nimmt ein Formular von Besuchern entgegen (POST). Es gibt keine Anmeldung und keine Sitzung: Eingaben prüfen, Menge begrenzen (LoginThrottle).
     *
     * @param callable(Request): Response $handler
     */
    public function form(string $path, callable $handler): void
    {
        $this->forms[self::address($path)] = [$this->module, $handler];
    }

    /**
     * Eigene Seite im Dashboard unter /admin/modules/<name> samt Menüpunkt. Login und CSRF sind geprüft, bevor der Handler läuft.
     * Er bekommt die Anfrage und das CSRF-Token für seine Formulare und gibt HTML für den Inhalt oder eine Response (Weiterleitung) zurück.
     *
     * @param string $icon Name aus /assets/icons.svg
     * @param callable(Request, string): (string|Response) $handler
     * @param (callable(): int)|null $count Zahl neben dem Menüpunkt, z. B. Offenes; läuft auf jeder Dashboard-Seite
     */
    public function addPage(string $name, string $label, string $icon, callable $handler, ?callable $count = null): void
    {
        if (preg_match('/^[a-z0-9-]+\z/', $name) !== 1) {
            throw new \InvalidArgumentException("Ungültiger Name für eine Modul-Seite: \"$name\"");
        }
        $this->pages[$name] = ['module' => $this->module, 'label' => $label, 'icon' => $icon, 'handler' => $handler, 'count' => $count];
    }

    /** @return array<string, array{label: string, icon: string, count: int}> Menüpunkte der Module */
    public function pages(): array
    {
        return array_map(function (array $page): array {
            try {
                $count = $page['count'] === null ? 0 : ($page['count'])();
            } catch (\Throwable $e) {
                $this->fail($page['module'], $page['label'], $e);
                $count = 0;
            }

            return ['label' => $page['label'], 'icon' => $page['icon'], 'count' => $count];
        }, $this->pages);
    }

    public function page(string $name, Request $request, string $csrf): string|Response|null
    {
        if (!isset($this->pages[$name])) {
            return null;
        }
        try {
            return ($this->pages[$name]['handler'])($request, $csrf);
        } catch (\Throwable $e) {
            $this->fail($this->pages[$name]['module'], $this->pages[$name]['label'], $e);
            throw $e;
        }
    }

    /** Anders als bei respond() wird ein Fehler zur 500: Wer etwas abschickt, muss merken, dass es nicht ankam. */
    public function submit(string $path, Request $request): ?Response
    {
        if (!isset($this->forms[$path])) {
            return null;
        }
        [$module, $handler] = $this->forms[$path];
        try {
            return $handler($request);
        } catch (\Throwable $e) {
            $this->fail($module, "form $path", $e);

            return new Response(500, 'Das hat nicht geklappt. Bitte versuche es später noch einmal.', ['Content-Type' => 'text/plain; charset=utf-8']);
        }
    }

    private static function address(string $path): string
    {
        if (preg_match('#^/[A-Za-z0-9._~-]+(/[A-Za-z0-9._~-]+)*$#', $path) !== 1 || $path === '/admin' || str_starts_with($path, '/admin/')) {
            throw new \InvalidArgumentException("Ungültige Adresse für ein Modul: \"$path\"");
        }

        return $path;
    }

    public function respond(string $path): ?Response
    {
        if (!isset($this->routes[$path])) {
            return null;
        }
        [$module, $handler] = $this->routes[$path];
        try {
            $response = $handler();
            if (!$response instanceof Response) {
                throw new \UnexpectedValueException('muss eine Response zurückgeben');
            }

            return $response;
        } catch (\Throwable $e) {
            $this->fail($module, "route $path", $e);

            return null;
        }
    }

    private function fail(string $module, string $what, \Throwable $e): void
    {
        $message = "Erweiterung für \"$what\": {$e->getMessage()} (" . basename($e->getFile()) . ":{$e->getLine()})";
        $this->report === null ? error_log($message) : ($this->report)($message, $module, $e);
    }
}
