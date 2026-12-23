# Module

Ein Modul ist ein Ordner mit einer `module.php`, die eine Funktion zurückgibt. Die Funktion bekommt `Blocc\Core\Hooks` und meldet an, was sie ändern will. Es gibt kein Plugin-System, keine Installation und keine Konfiguration: Ordner hinein = aktiv, Ordner heraus = weg. Sobald ein Modul da ist, zeigt das Dashboard den Menüpunkt „Module“ mit Name und Status.

## Ein Modul einbauen

1. ZIP des Moduls entpacken.
2. Den Ordner des Moduls per FTP in den Ordner `modules` des Blogs kopieren. Die `module.php` muss direkt darin liegen:

   ```
   modules/
     comments/
       module.php
   ```

3. Im Dashboard unter „Module“ nachsehen: „Aktiv“ heißt, es läuft, „Inaktiv“, dass es abgeschaltet ist. Bei „Fehler“ steht der Grund daneben.

Abschalten: einen Unterstrich vor den Ordnernamen setzen (`_comments`). Entfernen: Ordner löschen. Module laufen mit vollem Zugriff auf das Blog, also nur aus Quellen einbauen, denen du vertraust.

## Ein eigenes Modul schreiben

Beispiel: ein Satz unter jedem Beitrag. Die Datei `modules/danke/module.php` anlegen:

```php
<?php

declare(strict_types=1);

use Blocc\Core\Hooks;

return function (Hooks $hooks): void {
    $hooks->on('post_after', fn(string $html, string $slug): string => $html . '<p class="danke">Danke fürs Lesen!</p>');
};
```

Das ist alles, der Satz erscheint sofort. Das Aussehen kommt in den Custom Code, etwa `.danke { margin-top: 2rem; font-style: italic; }`.

Eine Vorlage mit allen Möglichkeiten liegt in `modules/_beispiel`: Ordner kopieren, den Unterstrich weglassen, Unnötiges löschen. Wie Formular, Dashboard-Seite und eigene Dateien zusammenspielen, zeigt `modules/comments`.

## Erweiterungsstellen

| Name        | Bekommt                  | Gibt zurück             |
|-------------|--------------------------|-------------------------|
| `head`      | bisheriges HTML          | HTML für den `<head>`   |
| `footer`    | bisheriges HTML          | HTML am Ende der Fußzeile |
| `post_html` | HTML des Beitrags, Slug  | geändertes HTML         |
| `post_after`| bisheriges HTML, Slug    | HTML unter dem Beitrag  |
| `sidebar`   | bisheriges HTML          | HTML am Ende der Seitenleiste (nur wenn sie eingeschaltet ist) |

## Ereignisse und eigene Adressen

- `post_saved` (bekommt den `Post`) und `post_deleted` (bekommt den Slug) melden, was im Admin passiert. Ein Umzug auf eine neue Adresse meldet erst `post_moved` (alter und neuer Slug), dann `post_deleted` für die alte und `post_saved` für die neue. Entwürfe werden mitgemeldet: `$post->draft` selbst prüfen. Ein Fehler in einem Modul stoppt die anderen nicht.
- `$hooks->route('/llms.txt', fn () => new Response(...))` liefert eine eigene Adresse. Eingebaute Adressen, Beiträge und Seiten gehen vor, `/admin` ist gesperrt. Eine Adresse besteht aus Buchstaben, Ziffern und `._~-`, Teile mit `/` getrennt. Der Handler bekommt keine Argumente und läuft bei jedem Aufruf (kein Seiten-Cache), also schnell halten.
- `$hooks->form('/gruss', fn (Request $r) => new Response(...))` nimmt ein Formular von Besuchern entgegen (POST), nur von der eigenen Website. Es gibt keine Anmeldung und keine Sitzung: Eingaben prüfen und die Menge mit `LoginThrottle` begrenzen.
- `$hooks->addPage('notizen', 'Notizen', 'puzzle', fn (Request $r, string $csrf) => '<p>…</p>', fn () => 3)` legt eine Seite unter `/admin/modules/notizen` samt Menüpunkt an. Login und CSRF sind geprüft, bevor die Funktion läuft; jedes Formular braucht `<input type="hidden" name="csrf" value="…">` mit dem übergebenen Token. Zurück kommt HTML für den Inhalt oder eine Response (Weiterleitung, mit `?saved=1` erscheint „Gespeichert.“). Die letzte Funktion ist optional und liefert die Zahl neben dem Menüpunkt.
- Daten eines Moduls gehören nach `content/`, Zugangsdaten (z. B. ein IndexNow-Schlüssel) in `config/local.php`, Skripte nach `public/assets/` oder über `route()`. Das Backup enthält nur Beiträge, Seiten, Kommentare, Einstellungen, Bilder und Custom Code.

## Regeln

- Die Funktionen laufen in der Reihenfolge der Ordnernamen, jede bekommt das Ergebnis der vorigen.
- Rückgabe muss ein Text sein. Wirft eine Funktion oder gibt sie etwas anderes zurück, wird sie übersprungen, und die Seite erscheint ohne ihre Änderung. Der Fehler steht im PHP-Log und mit Zeitpunkt im Dashboard unter „Module“, bis sich die `module.php` ändert oder eine Woche lang keiner mehr auftritt.
- Das HTML wird nicht maskiert. Module sind Code des Betreibers.
- Die Sicherheitsrichtlinie (CSP) erlaubt nur eigene Dateien: `<script src="/assets/…">` ja, Inline-`<script>`/`<style>` nein.
- Ein Modul, das beim Laden fehlschlägt, wird übersprungen; die anderen laufen weiter. Der Fehler steht im Dashboard unter „Module“.
- Ordner mit `_` am Anfang sind abgeschaltet und werden nicht geladen. Im Dashboard stehen sie als „Inaktiv“, nur die Vorlage `_beispiel` fehlt dort.
- Seiten kommen aus dem Cache. Kommt ein Modul dazu, fällt es weg oder ändert sich seine `module.php`, entstehen sie von selbst neu. Nach Änderungen an weiteren Dateien eines Moduls `bin/clear-cache` ausführen oder im Dashboard etwas speichern.

## Mitgeliefert: Kommentare

`modules/comments` steht unter „Module“ als „Comments“. Es ist aus, bis du es im Dashboard unter „Kommentare“ einschaltest; dort liegt auch die Moderation. Besucher geben Namen und Text an, E-Mail (sieht nur der Betreiber) und Website (verlinkt den Namen) sind freiwillig. Eine Stunde lang können sie ihren Kommentar ändern oder löschen. Gespeichert wird je Beitrag eine Datei in `content/comments/`, ohne IP-Adresse. Wer das Modul nicht will, löscht den Ordner.

Ein bestehendes Blog bekommt das Modul nicht über das Update, denn Updates fassen `modules/` nie an: erst auf 1.1.0 aktualisieren, dann [blocc2_modul_comments.zip](https://github.com/k0r37k1/blocc2/releases/latest/download/blocc2_modul_comments.zip) wie oben einbauen.
