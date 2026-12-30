<?php

declare(strict_types=1);

namespace Blocc\Models;

use Blocc\Core\AtomicFile;
use Blocc\Core\JsonFile;
use Blocc\Core\Response;

/**
 * Schützt das Blog und sagt dem Betreiber Bescheid: Sperren, Protokoll, Fehler, Dateiprüfung, Mails. Alles liegt in storage/security, ohne fremden Dienst.
 * Nichts davon darf je eine Seite kaputtmachen: Was hier scheitert, landet im PHP-Log.
 *
 * @phpstan-import-type Finding from Integrity
 * @phpstan-type Event array{kind: string, text: string, ip: string, time: int, count: int}
 */
final class Security
{
    /** Sperrt Dateien eines Ordners, aber nicht die Adresse selbst: Eine Seite des Blogs darf „/app“ oder „/content“ heißen. */
    public const DENY = "# Von Blocc 2 angelegt: Dateien in diesem Ordner sind von außen nicht abrufbar.\n<FilesMatch \"\\.\">\n\tRequire all denied\n</FilesMatch>\n";
    /** Inhalt der Testdateien, mit denen das Dashboard prüft, ob die Sperre wirkt. */
    public const PROBE = 'Diese Datei darf im Browser nicht zu sehen sein.';
    public const PROBED = ['config', 'content', 'storage'];
    private const LOCKED = ['app', 'config', 'content', 'modules', 'storage', 'themes', 'vendor'];
    private const UPLOADS_OLD = 'a4c1f0d374bbfb0c28861802e5587e94f540f53e286e898fbd31f9448874ac4d';
    public const UPLOADS = <<<'TXT'
        # Hochgeladene Dateien sind Bilder: Programme und HTML liefert der Server hier nie aus, auch nicht mit doppelter Endung wie x.php.webp.
        <FilesMatch "(?i)(\.(php[0-9]?|phtml|pht|phps|phar|cgi|pl|py|sh|shtml|aspx?|jsp|html?)(\.|$)|^\.)">
        	Require all denied
        </FilesMatch>

        # Bildnamen enthalten die Größe und ändern sich nicht: 30 Tage cachen.
        <IfModule mod_headers.c>
        	Header set Cache-Control "public, max-age=2592000"
        </IfModule>
        TXT . "\n";
    private const DECOY_USER = 'redaktion';
    private const DAY = 86400;
    private const MAX_EVENTS = 300;
    private const IP_DAYS = 7;
    private const EVENT_DAYS = 90;
    /** Erste Fassung je PHP-Reihe ohne die ausgenutzten Lücken CVE-2026-109618 und CVE-2026-109619. */
    private const SAFE_PHP = '8.5.12';

    public readonly ErrorLog $errors;
    public readonly Integrity $integrity;
    private readonly JsonFile $events;
    private readonly JsonFile $state;
    private readonly LoginThrottle $blocks;

    /**
     * Teilen sich Besucher hinter einem Proxy eine Adresse, träfe eine Sperre alle.
     *
     * @param bool $blocking false, wenn die Adresse sicher keinem einzelnen Besucher gehört (privates Netz)
     * @param bool $forwarded Kopf eines Proxys in dieser Anfrage. Jeder kann ihn erfinden, deshalb zählt der Stand vom letzten Login des Betreibers
     */
    public function __construct(private readonly string $root, string $publicKey = Update::PUBLIC_KEY, private readonly bool $blocking = true, private readonly bool $forwarded = false)
    {
        $this->errors = new ErrorLog($root);
        $this->integrity = new Integrity($root, $publicKey);
        $this->events = new JsonFile($root . '/storage/security/events.json');
        $this->state = new JsonFile($root . '/storage/security/state.json');
        $this->blocks = new LoginThrottle($root . '/storage/security/blocks.json', 3, 3600);
    }

    public static function phpOutdated(string $version = PHP_VERSION): bool
    {
        return version_compare($version, self::SAFE_PHP, '<');
    }

    /**
     * Steht vor jeder öffentlichen Seite. Drei Angriffe in einer Stunde sperren die Adresse.
     *
     * @param bool $foreign von einer fremden Website ausgelöst: zählt nicht, sonst könnte sie Besucher über eingebettete Bilder aussperren
     * @param \Closure(): Response $handle
     */
    public function guard(string $uri, string $ip, int $now, bool $foreign, \Closure $handle): Response
    {
        if ($this->quiet(fn(): bool => $this->blocks->isBlocked($ip, $now) && $this->blocking(), false)) {
            return self::refuse(403, 'Zugriff vorübergehend gesperrt.');
        }
        $attack = Shield::attack($uri, 200);
        $response = $attack === null ? $handle() : self::refuse(400, 'Ungültige Anfrage.');
        $attack ??= Shield::attack($uri, $response->status);
        if ($attack !== null) {
            $this->quiet(function () use ($attack, $uri, $ip, $now, $foreign): void {
                $this->log($attack, $uri, $ip, $now);
                if ($foreign || !$this->blocking()) {
                    return;
                }
                $this->blocks->recordFailure($ip, $now);
                if ($this->blocks->isBlocked($ip, $now)) {
                    $this->block($ip, $now); // die Stunde zählt ab jetzt, nicht ab dem ersten Angriff
                    $this->log('blocked', 'Drei Angriffe in einer Stunde', $ip, $now);
                }
            });
        }

        return $response;
    }

    private function blocking(): bool
    {
        return $this->blocking && !($this->state->read()['forwarded'] ?? $this->forwarded);
    }

    private function block(string $ip, int $now): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->blocks->recordFailure($ip, $now);
        }
    }

    private static function refuse(int $status, string $text): Response
    {
        return new Response($status, $text, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function blocked(int $now): int
    {
        return $this->blocks->blocked($now);
    }

    public function unblock(): void
    {
        @unlink($this->root . '/storage/security/blocks.json');
    }

    /** Protokoll ohne Inhalte und ohne vollständige IP-Adresse; Wiederholungen eines Tages werden gezählt. */
    public function log(string $kind, string $text, string $ip, int $now): void
    {
        $this->quiet(fn() => $this->events->update(function (array $all) use ($kind, $text, $ip, $now): array {
            $text = mb_substr(trim((string) preg_replace('/[\p{Cc}\s]+/u', ' ', mb_scrub(explode('?', $text, 2)[0]))), 0, 200);
            $new = ['kind' => $kind, 'text' => $text, 'ip' => self::shorten($ip), 'time' => $now, 'count' => 1];
            foreach ($all as $i => $e) {
                if ([$e['kind'], $e['text'], $e['ip']] === [$kind, $text, $new['ip']] && $e['time'] > $now - self::DAY) {
                    $new['count'] += $e['count'];
                    unset($all[$i]);
                }
            }

            return array_slice([$new, ...$all], 0, self::MAX_EVENTS);
        }));
    }

    /** @return list<Event> neue zuerst */
    public function events(): array
    {
        /** @var list<Event> $all */
        $all = array_values($this->events->read());

        return $all;
    }

    private static function shorten(string $ip): string
    {
        return str_ends_with($ip, '/64') ? implode(':', str_split(substr($ip, 0, 12), 4)) . '::' : (string) preg_replace('/\.\d+\z/', '.0', $ip);
    }

    /** @param 'php'|'module' $source */
    public function error(\Throwable $e, string $where, int $now, string $source = 'php'): void
    {
        // Gezählt wird die erste Stelle im eigenen Code: Ein Fehler tief in einer Bibliothek kommt meist von dort.
        $place = [$e->getFile(), $e->getLine()];
        foreach ([['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()] as $frame) {
            if (isset($frame['file'], $frame['line']) && !str_contains($frame['file'], '/vendor/')) {
                $place = [$frame['file'], $frame['line']];
                break;
            }
        }
        $this->report($source, $e::class, $e->getMessage(), $place[0], $place[1], $where, $now);
    }

    /** @param 'php'|'module' $source */
    public function report(string $source, string $type, string $message, string $file, int $line, string $where, int $now): void
    {
        $this->quiet(function () use ($source, $type, $message, $file, $line, $where, $now): void {
            $state = $this->errors->add($source, $type, $message, $file, $line, $where, $now, $entry);
            if ($entry === null || $state === 'known' || !$this->mails()['errors']) {
                return;
            }
            $this->alert(
                'Fehler im Blog',
                ($state === 'back' ? 'Ein erledigter Fehler ist wieder da' : 'Im Blog ist ein neuer Fehler aufgetreten') . ":\n\n{$entry['type']}: {$entry['message']}\n{$entry['file']}, Zeile {$entry['line']}\nBei: {$entry['where']}\n\nWeitere gleiche Fehler zählt das Dashboard unter „Sicherheit“, ohne neue Mail.",
                $now,
            );
        });
    }

    /** Fehler aus einem Browser. Jeder kann so etwas schicken: begrenzt, nur im Dashboard, nie per Mail. */
    public function browserError(string $message, string $file, int $line, string $page, string $ip, int $now): void
    {
        $this->quiet(function () use ($message, $file, $line, $page, $ip, $now): void {
            $throttle = new LoginThrottle($this->root . '/storage/security/browser.json', 10, 3600);
            if (!$throttle->isBlocked($ip, $now)) {
                $throttle->recordFailure($ip, $now);
                $this->errors->add('js', 'JavaScript', $message, (string) parse_url($file, PHP_URL_PATH), $line, (string) parse_url($page, PHP_URL_PATH), $now);
            }
        });
    }

    /**
     * Nur diese beiden lassen sich abschalten. Warnungen zu Login, Backup, Dateien und Köder kommen immer.
     *
     * @return array{errors: bool, digest: bool}
     */
    public function mails(): array
    {
        $off = $this->state->read()['off'] ?? [];

        return ['errors' => !in_array('errors', $off, true), 'digest' => !in_array('digest', $off, true)];
    }

    public function setMails(bool $errors, bool $digest): void
    {
        $off = array_keys(array_filter(['errors' => !$errors, 'digest' => !$digest]));
        $this->state->update(fn(array $s): array => ['off' => $off] + $s);
    }

    /** Merkt eine Mail vor; verschickt wird sie nach der Antwort von deliver(). $urgent geht vor. */
    public function alert(string $subject, string $text, int $now, bool $urgent = false): void
    {
        $this->quiet(fn() => $this->state->update(function (array $s) use ($subject, $text, $now, $urgent): array {
            $mail = ['subject' => $subject, 'text' => $text, 'time' => $now, 'urgent' => $urgent];
            $s['outbox'] = array_slice($urgent ? [$mail, ...$s['outbox'] ?? []] : [...$s['outbox'] ?? [], $mail], 0, 30);

            return $s;
        }));
    }

    /**
     * Höchstens zehn Mails am Tag, zwanzig für Dringendes. Scheitert der Versand, wird es nach einer Stunde noch einmal versucht.
     *
     * @param \Closure(string, string): ?string $send Betreff, Text; Fehlertext oder null = verschickt
     */
    public function deliver(\Closure $send, int $now): void
    {
        $this->quiet(function () use ($send, $now): void {
            while (($this->state->read()['outbox'] ?? []) !== []) {
                $mail = null;
                $this->state->update(function (array $s) use (&$mail, $now): array {
                    $s['sent'] = array_values(array_filter($s['sent'] ?? [], fn(int $t): bool => $t > $now - self::DAY));
                    $next = $s['outbox'][0] ?? null;
                    if ($next === null || ($s['retry'] ?? 0) > $now || count($s['sent']) >= ($next['urgent'] ? 20 : 10)) {
                        return $s;
                    }
                    $mail = $next;
                    array_shift($s['outbox']); // vor dem Senden heraus, damit zwei Anfragen sie nicht beide verschicken
                    $s['sent'][] = $now;

                    return $s;
                });
                if ($mail === null) {
                    return;
                }
                try {
                    $error = $send($mail['subject'], $mail['text']);
                } catch (\Throwable $e) {
                    $error = $e->getMessage();
                }
                if ($error !== null) {
                    $this->state->update(fn(array $s): array => ['outbox' => [$mail, ...$s['outbox'] ?? []], 'retry' => $now + 3600, 'sent' => array_slice($s['sent'] ?? [], 0, -1)] + $s);

                    return;
                }
            }
        });
    }

    /** Nach jedem Login. Unbekannter Browser oder unbekanntes Netz: Mail. Versionsnummern und die genaue Adresse wechseln ständig und zählen nicht. */
    public function loggedIn(string $ip, string $agent, int $now): void
    {
        $this->quiet(function () use ($ip, $agent, $now): void {
            $net = str_ends_with($ip, '/64') ? substr($ip, 0, 8) : implode('.', array_slice(explode('.', $ip), 0, 2));
            $marks = [hash('sha256', "net $net"), hash('sha256', 'agent ' . preg_replace('/\d+/', '', $agent))];
            $unknown = false;
            $this->state->update(function (array $s) use ($marks, $now, &$unknown): array {
                $known = array_filter($s['devices'] ?? [], fn(int $t): bool => $t > $now - 180 * self::DAY);
                $unknown = $known !== [] && array_diff($marks, array_keys($known)) !== [];

                return ['devices' => array_fill_keys($marks, $now) + $known, 'forwarded' => $this->forwarded] + $s;
            });
            $this->log('login', $unknown ? 'Neues Gerät oder neues Netz' : '', $ip, $now);
            if ($unknown) {
                $this->alert('Login mit neuem Gerät', 'Eben hat sich jemand mit einem neuen Gerät oder aus einem neuen Netz im Dashboard angemeldet (' . date('d.m.Y, H:i', $now) . ' Uhr, IP-Adresse ' . self::shorten($ip) . ").\n\nWarst du das? Dann ist alles gut.\n\nWenn nicht: Ändere sofort dein Passwort. Damit endet auch die fremde Sitzung.", $now, urgent: true);
            }
        });
    }

    /** Der Köder: Dieses Login steht nur in storage/zugangsdaten.txt. Wer es benutzt, hat Dateien vom Server gelesen. */
    public function decoy(string $user, string $password, string $ip, int $now): bool
    {
        $secret = $this->quiet(fn(): mixed => $this->state->read()['decoy'] ?? null, null);
        if (!is_string($secret) || mb_strtolower(trim($user)) !== self::DECOY_USER || !hash_equals($secret, $password)) {
            return false;
        }
        $first = false;
        $this->quiet(function () use ($ip, $now, &$first): void {
            $this->blocking() && $this->block($ip, $now);
            $this->state->update(function (array $s) use ($now, &$first): array {
                $first = ($s['decoyed'] ?? 0) <= $now - self::DAY;

                return $first ? ['decoyed' => $now] + $s : $s;
            });
        });
        $this->log('decoy', 'Köder-Login benutzt: Jemand hat Dateien vom Server gelesen', $ip, $now);
        if (!$first) { // eine Mail am Tag reicht, sonst verbrauchte er die Mails für andere Warnungen
            return true;
        }
        $this->alert('ALARM: Jemand hat Dateien deines Blogs gelesen', 'Eben wurde das Köder-Login benutzt (IP-Adresse ' . self::shorten($ip) . ").\n\nEs steht nur in der Datei storage/zugangsdaten.txt auf deinem Webspace und öffnet nichts. Wer es kennt, hat Dateien von dort gelesen, über eine Lücke, einen FTP-Zugang oder ein Backup.\n\nWas du jetzt tun solltest:\n1. Passwörter ändern: Webhoster, FTP, Dashboard und das Postfach für den Mailversand.\n2. Im Dashboard unter „Sicherheit“ nach veränderten Dateien sehen.\n3. Den Webhoster nach den Zugriffsprotokollen fragen.", $now, urgent: true);

        return true;
    }

    /** Aufräumen, Ordner sperren, Dateien prüfen. Der erste Besucher nach 24 Stunden löst es aus. @return bool false = heute schon gelaufen */
    public function daily(int $now): bool
    {
        if (($this->state->read()['daily'] ?? 0) > $now - self::DAY) {
            return false;
        }
        $due = false;
        $this->quiet(function () use ($now, &$due): void {
            $claimed = false;
            $this->state->update(function (array $s) use ($now, &$claimed): array {
                $claimed = ($s['daily'] ?? 0) <= $now - self::DAY;

                return $claimed ? ['daily' => $now] + $s : $s;
            });
            $due = $claimed; // erst wenn es gespeichert ist, sonst liefe die Prüfung bei jedem Besuch
        });
        if (!$due) {
            return false;
        }
        $this->quiet($this->protect(...));
        $this->quiet(fn() => $this->errors->prune($now));
        $this->quiet(fn() => $this->blocks->prune($now));
        $this->quiet(fn() => $this->sumUp($now)); // vor dem Aufräumen, es zählt Ereignisse
        $this->quiet(fn() => $this->events->update(fn(array $all): array => array_values(array_map(
            fn(array $e): array => $e['time'] > $now - self::IP_DAYS * self::DAY ? $e : ['ip' => ''] + $e,
            array_filter($all, fn(array $e): bool => $e['time'] > $now - self::EVENT_DAYS * self::DAY),
        ))));
        $this->quiet(fn() => $this->mailFindings($now));

        return true;
    }

    /** Legt an, was das Update nicht mitbringen kann. Eigene Regeln des Betreibers bleiben. */
    public function protect(): void
    {
        $new = [];
        foreach (self::LOCKED as $dir) {
            if (is_dir("$this->root/$dir") && !is_link("$this->root/$dir") && !is_file("$this->root/$dir/.htaccess")) {
                AtomicFile::write("$this->root/$dir/.htaccess", self::DENY);
                $new[] = "$dir/.htaccess";
            }
        }
        foreach (self::PROBED as $dir) {
            is_dir("$this->root/$dir") && !is_file("$this->root/$dir/probe.txt") && AtomicFile::write("$this->root/$dir/probe.txt", self::PROBE);
        }
        $uploads = $this->root . '/public/uploads/.htaccess';
        if (is_dir(dirname($uploads)) && (!is_file($uploads) || hash_file('sha256', $uploads) === self::UPLOADS_OLD)) {
            AtomicFile::write($uploads, self::UPLOADS);
            $new[] = 'public/uploads/.htaccess';
        }
        $new === [] || $this->integrity->trust($new);
        if (!is_string($this->state->read()['decoy'] ?? null)) {
            $this->state->update(fn(array $s): array => $s + ['decoy' => bin2hex(random_bytes(8))]);
        }
        $file = $this->root . '/storage/zugangsdaten.txt';
        is_file($file) || AtomicFile::write($file, "Dashboard, Zweitzugang\nBenutzername: " . self::DECOY_USER . "\nPasswort: {$this->state->read()['decoy']}\n", 0o600);
    }

    /** @return list<string> Adressen der Testdateien, die es wirklich gibt */
    public function probes(): array
    {
        return array_map(fn(string $dir): string => "/$dir/probe.txt", array_values(array_filter(self::PROBED, fn(string $dir): bool => is_file("$this->root/$dir/probe.txt"))));
    }

    /** @return list<Finding> */
    public function findings(): array
    {
        $findings = $this->integrity->check();
        $this->quiet(fn() => $this->state->update(fn(array $s): array => ['found' => count($findings)] + $s));

        return $findings;
    }

    /** Offene Fehler und auffällige Dateien, für das Menü. Die Dateien stammen aus der letzten Prüfung. */
    public function open(): int
    {
        return $this->errors->open() + (int) ($this->state->read()['found'] ?? 0);
    }

    /** Custom Code kam gerade aus dem Dashboard: kein Fund für die Dateiprüfung. */
    public function customCodeChanged(): void
    {
        $this->quiet(fn() => $this->integrity->trust(['public/assets/eigen.css', 'public/assets/eigen.js']));
    }

    public function backupTaken(string $ip, int $now): void
    {
        $this->log('backup', '', $ip, $now);
        $this->alert('Backup heruntergeladen', 'Eben wurde im Dashboard ein Backup mit allen Inhalten heruntergeladen (' . date('d.m.Y, H:i', $now) . ' Uhr, IP-Adresse ' . self::shorten($ip) . ").\n\nWarst du das nicht? Dann ändere sofort dein Passwort.", $now, urgent: true);
    }

    private function mailFindings(int $now): void
    {
        $findings = $this->findings();
        $new = [];
        $this->state->update(function (array $s) use ($findings, &$new): array {
            $new = array_filter($findings, fn(array $f): bool => !in_array($f['id'], $s['mailed'] ?? [], true));

            return ['mailed' => array_column($findings, 'id')] + $s;
        });
        if ($new === []) {
            return;
        }
        $words = ['changed' => 'geändert', 'missing' => 'fehlt', 'foreign' => 'fremd'];
        $lines = array_map(fn(array $f): string => "- {$f['path']} ({$words[$f['status']]})", array_slice($new, 0, 20));
        $this->log('files', count($new) === 1 ? '1 auffällige Datei' : count($new) . ' auffällige Dateien', '', $now);
        $this->alert('Dateien im Blog haben sich geändert', "Bei der täglichen Prüfung sind Dateien aufgefallen:\n\n" . implode("\n", $lines) . (count($new) > 20 ? "\nund " . (count($new) - 20) . ' weitere' : '')
            . "\n\nHast du selbst etwas hochgeladen oder bearbeitet? Dann bestätige es im Dashboard unter „Sicherheit“.\n\nWenn nicht, war vielleicht jemand anderes auf deinem Webspace. Dort siehst du, was sich geändert hat, und kannst es zurückholen.", $now, urgent: true);
    }

    /** Bots klopfen täglich an: höchstens eine Mail pro Woche. */
    private function sumUp(int $now): void
    {
        $since = max((int) ($this->state->read()['digest'] ?? 0), $now - 7 * self::DAY);
        $count = array_sum(array_column(array_filter($this->events(), fn(array $e): bool => $e['kind'] === 'blocked' && $e['time'] > $since), 'count'));
        if ($this->mails()['digest'] && $count > 0 && ($this->state->read()['digest'] ?? 0) <= $now - 7 * self::DAY) {
            $this->state->update(fn(array $s): array => ['digest' => $now] + $s);
            $this->alert('Angriffe abgewehrt', ($count === 1 ? 'Eine Adresse wurde gesperrt' : "$count Sperren gab es") . ", weil von dort Angriffe kamen. Du musst nichts tun.\n\nWas genau versucht wurde, steht im Dashboard unter „Sicherheit“. Diese Mail kommt höchstens einmal pro Woche.", $now);
        }
    }

    /**
     * @template T
     * @param \Closure(): T $do
     * @param T $fallback
     * @return T
     */
    private function quiet(\Closure $do, mixed $fallback = null): mixed
    {
        set_error_handler(static fn(): bool => true, E_WARNING | E_NOTICE);
        try {
            return $do();
        } catch (\Throwable $e) {
            error_log('Sicherheit: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());

            return $fallback;
        } finally {
            restore_error_handler();
        }
    }
}
