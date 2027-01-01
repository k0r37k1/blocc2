# Blocc 2

[![Testabdeckung](https://coveralls.io/repos/github/k0r37k1/blocc2/badge.svg?branch=main)](https://coveralls.io/github/k0r37k1/blocc2?branch=main)

Ein schlankes Blog ohne Datenbank. Beiträge sind einfache Markdown-Dateien, geschrieben wird im eigenen Dashboard. Es läuft mit reinem PHP auf normalem Webspace: entpacken, hochladen, anmelden, losschreiben.

Blocc 2 ist für alle gedacht, die ein eigenes Blog zu beliebigen Themen führen wollen, ohne ein großes CMS zu pflegen.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/screenshots/blog-dunkel.webp">
  <img src=".github/screenshots/blog.webp" alt="Startseite eines Beispielblogs mit Titelbild, Kategorien und Tags">
</picture>

## Das kann es

- **Schreiben:** Markdown-Editor mit Vorschau, Entwürfe, geplante Beiträge, Titelbilder, Kategorien und Tags
- **Lesen:** klassischer Blog-Aufbau, Light und Dark Mode, Archiv, Suche, Atom-Feed, Inhaltsverzeichnis, Code mit Farben
- **Gestalten:** Name, Logo, Akzentfarben, Profil mit Social Links, eigenes CSS und JavaScript
- **Absichern:** Zwei-Faktor-Authentifizierung, Änderungen am Zugang nur mit Code per Mail, andere wichtige Änderungen nur mit Passwort, Sperre nach 5 Fehlversuchen
- **Überwachen:** tägliche Prüfung auf veränderte Dateien, Abwehr von Angriffen, Fehlerübersicht, Mail bei Wichtigem, alles ohne fremden Dienst
- **Pflegen:** Backup als ZIP, unterschriebene Updates, beides im Dashboard
- **Erweitern:** [Module](#module) als einfache Ordner, Kommentare mit Moderation sind dabei

Newsletter und ein Plugin-System gibt es bewusst nicht.

## Screenshots

| Beitrag | Kommentare |
|---|---|
| ![Beitrag mit Titelbild und Inhaltsverzeichnis](.github/screenshots/beitrag.webp) | ![Kommentare mit Antwort des Autors und Formular](.github/screenshots/kommentare.webp) |

| Dashboard | Dashboard im Dark Mode |
|---|---|
| ![Liste der Beiträge mit Status](.github/screenshots/dashboard.webp) | ![Liste der Beiträge im Dark Mode](.github/screenshots/dashboard-dunkel.webp) |

| Editor | Moderation |
|---|---|
| ![Markdown-Editor mit Details zum Beitrag](.github/screenshots/editor.webp) | ![Kommentare freigeben oder löschen](.github/screenshots/moderation.webp) |

<p>
  <img src=".github/screenshots/handy-blog.webp" width="260" alt="Startseite auf dem Handy">
  <img src=".github/screenshots/handy-beitrag.webp" width="260" alt="Beitrag auf dem Handy">
</p>

## Voraussetzungen

- PHP 8.5 oder neuer mit `mbstring`, `gd`, `zip` und `sodium`; mit `exif` werden Handyfotos richtig herum gedreht
- Apache mit `mod_rewrite`. Für andere Webserver liegt keine Konfiguration bei: Das Webverzeichnis muss auf `public/` zeigen, und unbekannte Adressen müssen an `public/index.php` gehen.
- eine eigene Domain oder Subdomain, kein Unterordner
- Schreibrechte für PHP in den Ordnern des Blogs (meist 755)

## Einrichtung

1. `blocc2_full.zip` entpacken und den **Inhalt** des Ordners `blocc2` auf den Webspace kopieren, auch die versteckte Datei `.htaccess`.
2. Wenn möglich, das Webverzeichnis beim Hoster auf den Ordner `public` stellen. Sonst leitet die `.htaccess` dorthin weiter.
3. `/admin` aufrufen. Dabei entsteht auf dem Webspace die Datei `storage/auth/erster-login.txt` mit einem zufälligen Passwort. Per FTP oder im Dateimanager öffnen und mit Benutzername `admin` und diesem Passwort anmelden.
4. Den eigenen Login festlegen. Danach verschwindet die Datei.
5. Unter **Setup → Mailversand** dein Postfach eintragen, damit „Passwort vergessen?“ und Warnungen zuverlässig ankommen. Beim Speichern kommt eine Testmail. Dort lässt sich auch die Zwei-Faktor-Authentifizierung einschalten.

## Konfiguration

### Im Dashboard

| Bereich | Was du dort einstellst |
|---|---|
| **Einstellungen** | Name, Tagline, Logo, Beiträge pro Seite, Farbschema, Akzentfarben, Footer-Text, Kontakt-E-Mail |
| **Profil** | Name, Kurztext, Bild und Social Links |
| **Custom Code** | eigenes CSS und JavaScript |
| **Sicherheit** | Zustand, auffällige Dateien, Fehler, Protokoll, Auswahl der Mails |
| **Setup** | Login und Sicherheit, Mailversand, Backup, Update |

### In `config/local.php`

Meist nicht nötig. Für alles andere `config/local.php.example` als `config/local.php` kopieren und nur eintragen, was abweichen soll. `config/site.php` bitte nicht ändern, sonst passt das nächste Update nicht mehr.

| Schlüssel | Standard | Bedeutung |
|---|---|---|
| `url` | automatisch | feste Adresse, z. B. `https://example.org`, ohne `/` am Ende |
| `lang` | `de` | Sprachangabe der Seiten für Browser und Suchmaschinen; die Texte bleiben deutsch |
| `timezone` | `Europe/Berlin` | Zeitzone für Datum und geplante Beiträge |
| `debug` | `false` | nur zum Entwickeln: kein Seiten-Cache |
| `admin_auth` | `true` | nur zum Entwickeln: `false` öffnet das Dashboard ohne Anmeldung, geht nur auf `localhost` und mit fester `url` |

Was im Dashboard gespeichert ist, geht diesen Werten vor.

## Beiträge als Dateien

Jeder Beitrag liegt unter `content/posts/<adresse>/post.md`:

```markdown
---
title: Mein erster Beitrag
date: 2026-12-22 09:00
category: Alltag
tags: [Start, Blog]
summary: Kurzer Text für Übersicht und Suchmaschinen.
draft: true
---
Hier steht der **Text**.
```

Pflicht sind nur `title` und `date`. Nach Änderungen direkt an Dateien den Ordner `storage/cache` löschen oder im Dashboard etwas speichern.

## Module

Ein Modul ist ein Ordner in `modules`. Hineinkopieren schaltet es ein, löschen entfernt es. Name, Status und Fehler stehen im Dashboard unter „Module“.

| Modul | Was es kann | Download |
|---|---|---|
| **Comments** | Kommentare unter Beiträgen mit Antworten und Moderation, ohne Cookies und fremde Server | [blocc2_modul_comments.zip](https://github.com/k0r37k1/blocc2/releases/latest/download/blocc2_modul_comments.zip) |

In `blocc2_full.zip` ist „Comments“ schon enthalten. Bestehende Blogs ab Version 1.1.0 bauen es so ein:

1. ZIP entpacken und den Ordner `comments` per FTP in den Ordner `modules` kopieren.
2. Im Dashboard unter „Kommentare“ einschalten.

Eigene Module sind wenige Zeilen PHP: [Anleitung mit Beispiel](modules/README.md).

## Backup und Update

- **Backup:** Setup → Backup lädt Beiträge, Seiten, Bilder, Kommentare, Einstellungen und Custom Code als ZIP, nur mit Passwort. Der Login ist nicht enthalten.
- **Update:** Setup → Update nimmt `blocc2_update.zip`. Darin sind nur geänderte Dateien, deshalb keine veröffentlichte Version auslassen. Unechte oder unpassende Pakete werden abgelehnt.
- **Von Hand:** Der Weg per FTP steht in [LIESMICH.txt](release/LIESMICH.txt).

**Passwort weg und keine Mail?** Per FTP `storage/auth/admin.json` löschen. Dann `/admin` aufrufen und wie bei der Einrichtung mit dem Passwort aus `storage/auth/erster-login.txt` anmelden.

## Sicherheit

Die tägliche Prüfung startet mit dem ersten Besuch nach 24 Stunden, ein Cronjob ist nicht nötig. Alles liegt in `storage/security`.

- **Datei selbst geändert?** Im Dashboard unter „Sicherheit“ mit „Ist von mir“ bestätigen, zum Beispiel nach dem Einbau eines Moduls.
- **`storage/zugangsdaten.txt`** ist ein Köder und öffnet nichts. Benutzt jemand das Login darin, bekommst du sofort eine Mail.
- **Mails:** Warnungen zu Login, Backup, veränderten Dateien und Köder kommen immer. Mails zu neuen Fehlern und die Wochenübersicht der Angriffe lassen sich abschalten.
- **Sperren:** Drei Angriffe in einer Stunde sperren die IP-Adresse für eine Stunde. Hinter einem Proxy wie Cloudflare wird nur protokolliert.
- **Login:** Fünf Fehlversuche sperren die IP-Adresse für 15 Minuten. Ein Browser, in dem du schon angemeldet warst, zählt für sich, damit dich Fremde hinter einem Proxy nicht aussperren. Dafür setzt das Dashboard ein Cookie, Besucher des Blogs bekommen keins.
- **Datenschutz:** IP-Adressen werden gekürzt gespeichert und nach 7 Tagen gelöscht. Erwähne das Protokoll in deiner Datenschutzerklärung.
- **Grenzen:** Wer schon beliebigen Code auf dem Webspace ausführen kann, kann auch die Prüfung verändern. Das Passwort für den Mailversand muss Blocc 2 lesen können: Nimm dafür ein eigenes Postfach nur für das Blog.

## Entwicklung

Nach dem Klonen einmal:

```bash
php composer.phar install
bin/fetch-tailwind && bin/build
mkdir -p storage && cp -R release/content .
bin/serve
```

| Befehl | Zweck |
|---|---|
| `bin/serve` | Blog auf <http://localhost:8080> starten |
| `bin/build` | CSS bauen |
| `bin/check` | Tests, PHPStan, phpy (falls installiert), Code-Stil und Template-Prüfung |
| `bin/phpy` | Zweite Codeanalyse mit [DEVSENSE phpy](https://github.com/DEVSENSE/phpy) (`npm install -g phpy`) |
| `vendor/bin/php-cs-fixer fix` | Code-Stil automatisch richten |
| `npm ci --prefix e2e` | Browser-Tests einmalig installieren (Node und Chrome nötig) |
| `npm test --prefix e2e` | Blog und Dashboard im Browser prüfen, mit Barrierefreiheit nach WCAG 2.2 AA |
| `bin/clear-cache` | Cache leeren |
| `lefthook install` | Prüfungen vor jedem Commit und Push einschalten ([Lefthook](https://github.com/evilmartians/lefthook) nötig) |
| `bin/release` | Alles prüfen, auch auf bekannte Sicherheitslücken, und Pakete in `dist/` bauen |

Der Code folgt Model-View-Controller:

```
app/Models        Daten und Regeln
app/Views         Darstellung und Dashboard-Templates
app/Controllers   Blog und Dashboard
app/Core          Router, Session, Cache, Mail
themes/classic    Templates des Blogs
modules/          Erweiterungen
content/          Beiträge, Seiten, Einstellungen
public/           Webverzeichnis
```

Jede Änderung am Blog bekommt eine neue Version: das [Changelog](CHANGELOG.md) ergänzen, `version.json` hochzählen und `bin/release` starten. Ohne neue Nummer bricht der Bau ab. Zum Unterschreiben braucht es den geheimen Schlüssel in `~/.config/blocc2/signing.key`. Er gehört nie ins Projekt. Der Ordner `release/versions` muss aufgehoben werden, daraus entsteht das nächste Update. Wurden Versionen dazwischen nicht veröffentlicht, nennt `SEIT` die letzte veröffentlichte: `SEIT=1.1.3 bin/release`.

## Lizenz

[MIT](LICENSE). Mitgelieferte Software Dritter: [LICENSE-THIRD-PARTY.txt](LICENSE-THIRD-PARTY.txt), die PHP-Pakete bringen ihre Lizenzen in `vendor/` mit.
