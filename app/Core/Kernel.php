<?php

declare(strict_types=1);

namespace Blocc\Core;

use Blocc\Controllers\AdminController;
use Blocc\Controllers\BlogController;

/**
 * Zwischen Webserver und App: Seiten-Cache, ETag/304, Sicherheits-Header, 500 ohne Details.
 * Die App wird per Factory gebaut, damit ein Cache-Treffer sie gar nicht erst aufbaut.
 */
final class Kernel
{
    /** Cache speichert nur den Body, der Typ folgt aus dem Pfad. */
    private const TYPES = [
        '/feed' => 'application/atom+xml; charset=utf-8',
        '/sitemap.xml' => 'application/xml; charset=utf-8',
        '/robots.txt' => 'text/plain; charset=utf-8',
    ];
    // Phiki setzt Farben als style-Attribute (CSS-Variablen): nur Attribute erlauben, keine <style>-Blöcke, keine Scripts.
    private const SECURITY = [
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Content-Security-Policy' => "default-src 'self'; style-src-attr 'unsafe-inline'; img-src 'self' data:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
    ];

    /**
     * @param \Closure(): BlogController $appFactory
     * @param (\Closure(): AdminController)|null $adminFactory null = kein Admin
     * @param (\Closure(\Throwable): void)|null $report erfährt von jedem Fehler, der zur 500 wird
     */
    public function __construct(
        private readonly PageCache $cache,
        private readonly \Closure $appFactory,
        private readonly bool $cacheEnabled,
        private readonly ?\Closure $adminFactory = null,
        private readonly ?\Closure $report = null,
    ) {}

    /** @param Request|null $form abgeschicktes Formular für ein Modul; null, wenn es keines gibt oder es von einer fremden Website kommt */
    public function handle(string $method, string $uri, ?string $ifNoneMatch = null, ?Request $form = null): Response
    {
        return $this->guarded(fn() => $this->respond($method, $uri, $ifNoneMatch, $form));
    }

    /** Admin-Anfragen: nie gecacht, gleiche Header und gleiche 500-Behandlung wie die Leseseite. */
    public function admin(Request $request): Response
    {
        if ($request->method === 'GET' && $request->path === '/admin/') {
            return new Response(301, '', ['Location' => '/admin'] + self::SECURITY);
        }
        // Der Editor (CodeMirror) legt seine Stile zur Laufzeit als <style> an; dafür bekommt nur der Admin pro Anfrage einen Nonce.
        $nonce = base64_encode(random_bytes(16));
        $csp = str_replace("default-src 'self';", "default-src 'self'; style-src 'self' 'nonce-$nonce';", self::SECURITY['Content-Security-Policy']);

        return $this->guarded(
            fn() => $this->adminFactory === null
                ? new Response(404, 'Nicht gefunden', ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store'])
                : ($this->adminFactory)()->handle($request, $nonce),
            ['Cache-Control' => 'no-store'],
            ['Content-Security-Policy' => $csp],
        );
    }

    /**
     * @param \Closure(): Response $work
     * @param array<string, string> $errorHeaders
     * @param array<string, string> $overrides ersetzen die Standard-Sicherheitsheader (z. B. die Richtlinie des Admins)
     */
    private function guarded(\Closure $work, array $errorHeaders = [], array $overrides = []): Response
    {
        try {
            $response = $work();
        } catch (\Throwable $e) {
            error_log($e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            try {
                $this->report === null || ($this->report)($e);
            } catch (\Throwable) { // steht schon im Log; die Fehlerseite muss trotzdem kommen
            }
            $response = new Response(500, 'Interner Fehler', ['Content-Type' => 'text/plain; charset=utf-8'] + $errorHeaders);
        }

        return new Response($response->status, $response->body, $response->headers + $overrides + self::SECURITY, $response->file);
    }

    private function respond(string $method, string $uri, ?string $ifNoneMatch, ?Request $form): Response
    {
        $path = parse_url($uri, PHP_URL_PATH);
        $path = is_string($path) ? $path : '';
        $query = parse_url($uri, PHP_URL_QUERY);
        $query = is_string($query) ? $query : '';
        $readOnly = in_array($method, ['GET', 'HEAD'], true);

        // Eine Adresse, ein Ziel: „/blog/x/“ wird zu „/blog/x“. Führende Schrägstriche fallen weg, auch verkehrte (Browser lesen beide gleich), sonst wäre „//host/“ ein Weg aus der Seite hinaus.
        if ($readOnly && $path !== '/' && str_ends_with($path, '/')) {
            return new Response(301, '', ['Location' => '/' . ltrim(rtrim($path, '/'), '/\\') . ($query === '' ? '' : "?$query")]);
        }

        // Die Suche hängt von der Anfrage ab (?q=…) und wird deshalb nie zwischengespeichert.
        $cacheable = $this->cacheEnabled && $readOnly && $path !== '/suche';
        $cached = $cacheable ? $this->cache->read($path) : null;
        if ($cached !== null) {
            $response = new Response(200, $cached, ['Content-Type' => self::TYPES[$path] ?? Response::HTML]);
        } else {
            // HEAD läuft als GET, damit der ETag zum echten Body passt; der Body wird unten entfernt.
            $app = ($this->appFactory)();
            $response = $app->handle($readOnly ? 'GET' : $method, $path, $query, $form);
            // Der Cache kennt nur den Body: Antworten mit eigenen Headern (Adressen von Modulen) bleiben draußen.
            if ($cacheable && $response->status === 200 && $response->headers === ['Content-Type' => self::TYPES[$path] ?? Response::HTML]) {
                $this->cache->write($path, $response->body);
                $this->cache->expireAt($app->nextScheduled()?->getTimestamp());
            }
        }

        if ($response->status === 200) {
            $hash = md5($response->body);
            $etag = "\"$hash\"";
            $headers = $response->headers + ['ETag' => $etag, 'Cache-Control' => 'public, max-age=0, must-revalidate'];
            // Enthalten statt gleich: Apache macht beim Komprimieren „…-gzip“ daraus, Proxys setzen W/ davor.
            $response = str_contains($ifNoneMatch ?? '', $hash)
                ? new Response(304, '', $headers)
                : new Response(200, $response->body, $headers);
        }

        return $method === 'HEAD' ? $response->withoutBody() : $response;
    }
}
