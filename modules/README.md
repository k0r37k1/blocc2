# Module

Ein Modul ist ein Ordner mit einer `module.php`, die eine Funktion zurückgibt. Die Funktion bekommt `Blocc\Core\Hooks` und meldet an, was sie ändern will. Es gibt kein Plugin-System, keine Installation und keine Konfiguration: Ordner hinein = aktiv, Ordner heraus = weg.

## Erweiterungsstellen

| Name        | Bekommt                  | Gibt zurück             |
|-------------|--------------------------|-------------------------|
| `head`      | bisheriges HTML          | HTML für den `<head>`   |
| `footer`    | bisheriges HTML          | HTML am Ende der Fußzeile |
| `post_html` | HTML des Beitrags, Slug  | geändertes HTML         |
| `post_after`| bisheriges HTML, Slug    | HTML unter dem Beitrag  |
| `sidebar`   | bisheriges HTML          | HTML am Ende der Seitenleiste |

## Ereignisse und eigene Adressen

- `post_saved` (bekommt den `Post`) und `post_deleted` (bekommt den Slug) melden, was im Admin passiert. Ein Umzug auf eine neue Adresse meldet `post_deleted` für die alte und `post_saved` für die neue. Entwürfe werden mitgemeldet: `$post->draft` selbst prüfen. Ein Fehler in einem Modul stoppt die anderen nicht.
- `$hooks->route('/llms.txt', fn () => new Response(...))` liefert eine eigene Adresse. Eingebaute Adressen, Beiträge und Seiten gehen vor, `/admin` ist gesperrt. Eine Adresse besteht aus Buchstaben, Ziffern und `._~-`, Teile mit `/` getrennt. Der Handler läuft bei jedem Aufruf (kein Seiten-Cache), also schnell halten.
- Eigene Einstellungen, Admin-Seiten und Dateien gibt es für Module nicht: Zugangsdaten (z. B. ein IndexNow-Schlüssel) gehören in `config/local.php`, Skripte und Stile nach `public/assets/`.

## Regeln

- Die Funktionen laufen in der Reihenfolge der Ordnernamen, jede bekommt das Ergebnis der vorigen.
- Rückgabe muss ein Text sein. Wirft eine Funktion oder gibt sie etwas anderes zurück, wird sie übersprungen, der Fehler steht im PHP-Log, und die Seite erscheint ohne ihre Änderung.
- Das HTML wird nicht maskiert. Module sind Code des Betreibers.
- Die Sicherheitsrichtlinie (CSP) erlaubt nur eigene Dateien: `<script src="/assets/…">` ja, Inline-`<script>`/`<style>` nein.
- Ein Modul, das beim Laden fehlschlägt, wird übersprungen; die anderen laufen weiter.
- Ordner mit `_` am Anfang (`_beispiel`) sind Vorlagen und werden nicht geladen.
- Seiten kommen aus dem Cache. Nach dem Ändern eines Moduls `bin/clear-cache` ausführen oder im Admin etwas speichern.

Weitere Erweiterungsstellen (Admin-Seiten, Modul-Einstellungen) entstehen erst, wenn ein echtes Modul sie braucht.
