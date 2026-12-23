# Changelog

Alle wichtigen Änderungen an Blocc 2. Aufbau nach [Keep a Changelog](https://keepachangelog.com/de/1.1.0/), Versionen nach [Semantic Versioning](https://semver.org/lang/de/).

## [1.1.3] – 2026-12-23

### Behoben
- Überschriften wie „Comments“, „Sidebar“ oder „Autor“ in einem Beitrag stören die Seite nicht mehr: Das Kommentarformular funktioniert, und die Überschrift verschwindet nicht mit der Seitenleiste
- Sehr lange Titel und Dateinamen von Bildern führen nicht mehr zu einem internen Fehler
- Breite Tabellen scrollen auf dem Handy, statt Wörter mittendrin zu trennen
- Die Seite eines Tags zeigt seinen Namen („Küche“) statt der Adresse („kueche“)
- Gedruckt wird immer dunkel auf hell, ohne Menü, Seitenleiste und Formulare
- Das Datum des Feeds ändert sich auch, wenn ein älterer Beitrag überarbeitet wird
- Suchmaschinen können lesen, dass die Suchergebnisse nicht in den Index sollen
- Automatische Teaser enthalten keine Tabellenreste mehr

### Geändert
- Wer im Dashboard schreibt, bleibt angemeldet: Tippen zählt als Aktivität, nicht nur Klicken. Nach acht Stunden endet die Sitzung weiterhin
- Auf dem Handy passen alle Aktionen der Beitragsliste auf den Bildschirm; „Entwurf“ und „Geplant“ stehen dort unter dem Titel
- Barrierefreiheit: Kopieren wird angesagt, Fehlermeldungen bekommen beim Laden den Fokus, Menü und Umbenennen behalten ihn, Aktionen in Listen nennen ihren Eintrag, und die Vorschau liest nicht mehr den ganzen Beitrag vor
- Neue Installationen senden `X-Content-Type-Options` auch für Skripte, Stile und Bilder

## [1.1.1] – 2026-12-22

### Behoben
- Stürzt die Dashboard-Seite eines Moduls ab, bleibt das Menü stehen und die Meldung nennt das Modul

## [1.1.0] – 2026-12-22

### Neu
- Kommentare unter Beiträgen als Modul `modules/comments`: Antworten, Badge für den Autor, eigene Kommentare eine Stunde lang ändern oder löschen. Kommentare und Moderation lassen sich im Dashboard einzeln ein- und ausschalten, von Haus aus sind die Kommentare aus. E-Mail und Website sind freiwillig, die E-Mail sieht nur der Betreiber. Ohne IP-Adresse, Cookies und fremde Server. Bestehende Blogs bauen es mit `blocc2_modul_comments.zip` ein
- Anleitung zum Einbauen und Schreiben von Modulen mit fertigem Beispiel in `modules/README.md`
- Module können Formulare annehmen und eine eigene Seite im Dashboard mitbringen
- Das Backup enthält die Kommentare
- Menüpunkt „Module“ im Dashboard, sobald ein Modul im Ordner `modules` liegt: Name, Status und bei einem kaputten Modul der Fehler

### Behoben
- Ein neues, geändertes oder entferntes Modul wirkt sofort, nicht erst nach dem nächsten Speichern

## [1.0.2] – 2026-12-22

### Behoben
- Läuft die Sitzung beim Schreiben ab, geht kein Text mehr verloren: Er bleibt im Browser liegen, bis der Server ihn wirklich gespeichert hat, und der Login sagt, dass nichts gespeichert wurde
- Die Vorschau im Editor zeigt nach abgelaufener Sitzung eine Meldung statt der Login-Seite
- Geplante Beiträge und Seiten im Entwurf verlinken nicht mehr auf eine Seite, die es noch nicht gibt
- Das Jahr im Footer stimmt auch direkt nach dem Jahreswechsel
- Nach einem Update laden Browser sofort die neuen Skripte und Icons
- Das Feld „URL-Slug“ prüft die Eingabe wieder schon im Browser
- Der schwebende Blog-Knopf verdeckt am Seitenende nichts mehr

### Geändert
- Dashboard einheitlich: gleiche Abstände, gleiche Überschriftenhöhe, Speichern-Leiste mit „Abbrechen“ in jedem Formular, Status und „Ansehen“ auch bei Seiten, Passwörter überall einblendbar
- Hinweis nach dem Hochladen und Löschen
- Schwebende Knöpfe „Dashboard“, „Blog“ und „Nach oben“ als dunkle, runde Pille mit Schatten, im Dark Mode hell
- Beim Profil-Link zu X steht neben dem Icon jetzt „Twitter“ statt noch einmal „X“
- Medien und Editor laden bei vielen Bildern deutlich schneller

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
