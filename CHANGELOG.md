# Changelog

Alle wichtigen Änderungen an Blocc 2. Aufbau nach [Keep a Changelog](https://keepachangelog.com/de/1.1.0/), Versionen nach [Semantic Versioning](https://semver.org/lang/de/).

## [1.0.1] – 2026-12-22

### Sicherheit
- `league/commonmark` 2.11.1: Ein präparierter Markdown-Text kann nicht mehr den Speicher füllen (GHSA-3jp3-hwvj-8g9p)

### Behoben
- Kästchen in Aufgabenlisten haben jetzt einen Namen, Screenreader lesen „Erledigt“ oder „Offen“ vor

### Geändert
- Das Paket enthält nur noch Dateien, die das Blog braucht: 27 Entwicklerdateien fremder Pakete sind weg
- Code einheitlich nach PER-CS formatiert

## [1.0.0] – 2026-12-22

Erste Version von Blocc 2, komplett neu geschrieben: reines PHP und Markdown-Dateien statt Laravel und Datenbank.

### Neu

**Blog**
- Startseite mit Blättern, Archiv, Suche, Kategorien, Tags, statische Seiten
- Light und Dark Mode, ausblendbare Seitenleiste, Autor-Profil mit Social Links
- Inhaltsverzeichnis, verwandte Beiträge, Code mit Farben
- Atom-Feed, Sitemap und strukturierte Daten für Suchmaschinen
- Weiterleitung, wenn sich die Adresse eines Beitrags ändert

**Dashboard**
- Markdown-Editor mit Vorschau, Entwürfe, geplante Beiträge, Duplizieren
- Bilder hochladen, automatisch verkleinert und als WebP gespeichert
- Kategorien und Tags umbenennen oder entfernen
- Einstellungen, Profil, Custom Code (CSS und JavaScript)
- Setup für Login, Mailversand, Backup und Update

**Sicherheit**
- Kein Einrichtungsprogramm: Der mitgelieferte Login führt nur zum Festlegen des eigenen
- Login mit Benutzername oder E-Mail, Zwei-Faktor-Authentifizierung mit QR-Code und Recovery-Codes
- Änderungen an Passwort, Benutzername und E-Mail nur mit Code per Mail, „Passwort vergessen“ ebenso
- Sperre nach zu vielen Fehlversuchen
- Update-Pakete sind unterschrieben und enthalten nur geänderte Dateien

**Technik**
- Model-View-Controller, Seiten-Cache, Erweiterung über Module
- Läuft ab PHP 8.5 auf normalem Webspace mit Apache
