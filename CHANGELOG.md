# Changelog

Alle wichtigen Änderungen an Blocc 2. Aufbau nach [Keep a Changelog](https://keepachangelog.com/de/1.1.0/), Versionen nach [Semantic Versioning](https://semver.org/lang/de/).

## [1.3.3] – 2027-01-01

### Behoben
- Große Dateien, die nicht in ein Backup gehören, brauchen beim Wiederherstellen nicht mehr doppelt so viel Speicher

## [1.3.2] – 2027-01-01

### Sicherheit
- Ein frisches Blog lässt sich nicht mehr mit `admin` / `password` übernehmen. Das Passwort für den ersten Login ist zufällig und steht nur auf dem Webspace in `storage/auth/erster-login.txt`
- Fremde hinter demselben Proxy können dich nicht mehr aussperren: Ein Browser, in dem du schon angemeldet warst, hat seinen eigenen Zähler für Fehlversuche
- „Passwort vergessen“ lässt sich nicht mehr blockieren: Fordern andere Codes an, gilt deiner trotzdem weiter
- Sehr lange Suchanfragen bremsen den Server nicht mehr aus, die Suche nimmt höchstens 100 Zeichen
- Ein Backup kann keine Programme mehr einschleusen, die sich als Bild ausgeben
- Eine präparierte Adresse mit `\` leitet nicht mehr auf fremde Websites weiter
- Das Blog verrät seine PHP-Version nicht mehr

## [1.3.1] – 2026-12-31

### Behoben
- „Passwort vergessen“ klappt auch, wenn der Login nach zu vielen Fehlversuchen gesperrt ist. Vorher wurde dann bis zu 15 Minuten lang auch der richtige Code abgelehnt. Mit dem neuen Passwort ist der Login sofort wieder frei
- Die Mail mit dem Code geht erst nach der Antwort raus. Vorher ließ sich an der Dauer erkennen, ob es einen Benutzernamen gibt
- Eine Sperre nach drei Angriffen dauert wirklich eine Stunde ab dem dritten Angriff und lässt sich nicht mehr mit einem erfundenen Proxy-Kopf umgehen
- Nach „Original zurückholen“ und „In Quarantäne“ wird der Zwischenspeicher geleert, damit nichts vom veränderten Stand übrig bleibt
- Das Köder-Login schickt höchstens eine Mail am Tag und verdrängt keine anderen Warnungen
- Erfundene Fehlermeldungen aus Browsern verdrängen keine echten Fehler mehr, und jeder Fehler wird nur einmal gemeldet
- Warnmails gehen nicht mehr verloren, wenn der Versand abstürzt
- Die Suche mit `/suche/` am Ende gilt nicht mehr als Angriff

## [1.3.0] – 2026-12-31

### Neu
- Unter „Sicherheit“ lassen sich die Mails zu neuen Fehlern und die Wochenübersicht der Angriffe abschalten. Warnungen zu Login, Backup, veränderten Dateien und Köder kommen immer

### Geändert
- Wichtige Änderungen brauchen das Passwort: Einstellungen und Custom Code speichern, Backup wiederherstellen, auffällige Dateien bestätigen, zurückholen oder in Quarantäne schieben und die Auswahl der Mails

## [1.2.0] – 2026-12-30

### Neu
- Seite „Sicherheit“ im Dashboard: Zustand, auffällige Dateien, Fehler und Protokoll. Alles läuft auf dem eigenen Webspace, ohne fremden Dienst
- Tägliche Dateiprüfung: Geänderte, fehlende und fremde Dateien fallen auf, auch eingeschleuste PHP-Dateien in Uploads und Inhalten. Programmdateien lassen sich vergleichen und im Original zurückholen, fremde in Quarantäne verschieben
- Fehlerübersicht: PHP-, Modul- und JavaScript-Fehler, zusammengefasst nach Codestelle. Neue und wiedergekehrte PHP- und Modulfehler kommen per Mail
- Angriffe über die Adresse werden abgewiesen. Drei in einer Stunde sperren die IP-Adresse für eine Stunde. Steht ein Proxy wie Cloudflare vor dem Blog, wird nur protokolliert, weil eine Sperre sonst alle Besucher träfe
- Mails bei Login mit neuem Gerät, Download eines Backups und veränderten Dateien; Sperren höchstens einmal pro Woche zusammengefasst
- Köder-Login in `storage/zugangsdaten.txt`: Es öffnet nichts. Wer es benutzt, hat Dateien vom Server gelesen, und du bekommst sofort eine Mail
- Prüfung, ob Ordner wie `content` oder `storage` von außen abrufbar sind, und ein Hinweis auf veraltetes PHP

### Geändert
- Backup herunterladen geht nur noch mit Passwort und, wenn eingerichtet, dem Code aus der App
- Kommentare fragen nicht mehr nach der E-Mail-Adresse. Schon gespeicherte lassen sich im Dashboard unter „Kommentare“ mit einem Klick löschen. In bestehenden Blogs dafür den Ordner `modules/comments` durch den aus `blocc2_modul_comments.zip` ersetzen: Updates fassen Module nicht an
- Alle internen Ordner bekommen eine eigene Sperre für den Webserver, nicht nur `storage`
- Der Ordner für Uploads sperrt mehr Dateiarten, auch doppelte Endungen wie `x.php.webp`

### Behoben
- Bekannte Lücken in mitgelieferten Paketen geschlossen: Latte 3.1.12, CommonMark 2.13.1, Nette Utils 4.1.7, PHPMailer 7.5.3
- Das Paket enthält wieder die Farben für Code: Beiträge mit Code hätten sonst einen internen Fehler ergeben

## [1.1.4] – 2026-12-23

### Geändert
- Bilder für Profil, Logo und Beitrag sind sofort nach der Auswahl zu sehen, mit Hinweis, dass noch gespeichert werden muss. Entfernen ist ein Knopf statt eines Häkchens und lässt sich zurücknehmen
- Bilder lassen sich per Drag & Drop ablegen; falsches Format und zu große Dateien fallen sofort auf
- In den Medien startet der Upload direkt nach der Auswahl
- Das Profilbild hat überall eine passende Größe: 96 Pixel in der Seitenleiste, 64 unter Beiträgen, 40 bei Kommentaren, 32 bei Antworten
- Dashboard einheitlicher: Titel stehen auf jeder Seite an derselben Stelle, Karten heben sich im Dark Mode vom Hintergrund ab, Aktionen im Setup sind Knöpfe, und „Speichern“ ist im Editor die einzige kräftige Schaltfläche
- Backup und Update zeigen den Namen der gewählten Datei und nehmen sie auch per Drag & Drop
- Auf dem Handy und im Editor verdeckt der Knopf „Blog“ keine Felder mehr; der Weg zum Blog steht im Menü
- Feinere Rahmen um Felder und Knöpfe, im Dark Mode in ruhigem, warmem Grau statt fast Weiß
- Code in Beiträgen hat Farben, die zur Palette passen und auch bei Kommentaren gut lesbar sind
- Kommentare im Dashboard: Die Einstellungen sind eingeklappt, wartende Kommentare stehen oben
- Unter „Module“ stehen auch abgeschaltete Module („Inaktiv“) und Fehler, die erst im Betrieb auftreten, mit Zeitpunkt und Grund
- Beitrag bearbeiten: Kategorie, Tags und Teaser stehen vor Datum und URL-Slug

### Behoben
- Überlange Wörter in Titeln, Kategorien und Tags machen die Seite nicht mehr breiter als den Bildschirm. Sie werden mit Trennstrich umbrochen, bei Tags bleibt die Raute frei davor
- Geänderte Zeilen in Diff-Blöcken sind im Dark Mode lesbar
- Namen von Kategorien und Tags sind auf dem Handy vollständig zu sehen
- Unter „Kategorien & Tags“ blitzen beim Laden keine Formulare mehr auf
- Veraltet-Hinweise aus Bibliotheken füllen unter PHP 8.6 nicht mehr das Fehlerprotokoll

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
