<?php

declare(strict_types=1);

// Vorlage für ein Modul: Ordner kopieren, den Unterstrich vom Namen entfernen (z. B. modules/lesezeichen/), anpassen.
// Danach steht es im Dashboard unter „Module“, und die Seiten entstehen von selbst neu.

use Blocc\Core\Hooks;

return function (Hooks $hooks): void {
    // Zusätzliches Stylesheet oder Meta-Tag im <head>. Inline-<script> und -<style> verbietet die Sicherheitsrichtlinie.
    $hooks->on('head', fn(string $html): string => $html . '<meta name="author" content="Beispiel">');

    // Text am Ende der Fußzeile. Der Rückgabewert ist HTML und wird nicht maskiert: eigene Werte selbst mit htmlspecialchars() behandeln.
    $hooks->on('footer', fn(string $html): string => $html . '<p class="mt-1">Gebaut mit Blocc 2.</p>');

    // Veränderung des Beitragstextes; $slug sagt, welcher Beitrag gerade ausgegeben wird.
    $hooks->on('post_html', fn(string $html, string $slug): string => $html);

    // HTML unter dem Beitrag (vor den verwandten Beiträgen) und am Ende der Seitenleiste.
    $hooks->on('post_after', fn(string $html, string $slug): string => $html);
    $hooks->on('sidebar', fn(string $html): string => $html);

    // Ereignisse: kein Rückgabewert. Gut für Ping-Dienste, Newsletter-Warteschlange, Suchindex.
    $hooks->on('post_saved', function (Blocc\Models\Post $post): void {
        // $post->draft prüfen: auch Entwürfe werden gemeldet.
    });
    $hooks->on('post_moved', function (string $from, string $to): void {});
    $hooks->on('post_deleted', function (string $slug): void {});

    // Eigene Adresse, z. B. /llms.txt. Eingebaute Adressen, Beiträge und Seiten gehen vor; /admin ist tabu.
    $hooks->route('/beispiel.txt', fn(): Blocc\Core\Response => new Blocc\Core\Response(200, "Hallo\n", ['Content-Type' => 'text/plain; charset=utf-8']));

    // Eigene Seite im Dashboard unter /admin/modules/beispiel samt Menüpunkt. Formulare von Besuchern: siehe form() in modules/comments.
    $hooks->addPage('beispiel', 'Beispiel', 'puzzle', fn(Blocc\Core\Request $request, string $csrf): string => '<h1 class="page-title">Beispiel</h1>');
};
