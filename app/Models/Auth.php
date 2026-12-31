<?php

declare(strict_types=1);

namespace Blocc\Models;

use Blocc\Core\AtomicFile;
use Blocc\Core\Mail;
use Blocc\Core\Totp;

/**
 * Ein Admin: Benutzername oder E-Mail + Passwort (Argon2id, sonst bcrypt) + TOTP (abschaltbar; ein leerer Schlüssel heißt aus). Geheimnisse liegen in einer 0600-Datei außerhalb des Webroots.
 * Fehlversuche werden pro IP gezählt; ein TOTP-Code gilt nur einmal (Zeitschritt wird gemerkt), ein Ersatzcode ebenso (wird gelöscht).
 */
final class Auth
{
    private const MIN_PASSWORD_LENGTH = 12;
    /** Login einer frischen Kopie; gilt nur, solange es keine Datei mit eigenem Login gibt. */
    private const DEFAULT_USER = 'admin';
    private const DEFAULT_PASSWORD = 'password';
    private const RECOVERY_CODES = 10;
    private const TOO_SHORT = 'Das neue Passwort braucht mindestens ' . self::MIN_PASSWORD_LENGTH . ' Zeichen.';
    private const BLOCKED = 'Zu viele Versuche. Bitte später erneut versuchen.';
    private const CODE_SECONDS = 900; // so lange gilt ein Code aus der Mail

    /** @param array<string, int> $hashOptions Kosten für password_hash (Standard: PHP-Defaults) */
    public function __construct(
        private readonly string $file,
        private readonly LoginThrottle $throttle,
        private readonly array $hashOptions = [],
    ) {}

    public function isDefault(): bool
    {
        return !is_file($this->file);
    }

    /** Legt Zugangsdaten an (überschreibt vorhandene), zunächst nur mit Passwort; TOTP kommt mit enableTotp() dazu. */
    public function setup(string $user, string $email, string $password): void
    {
        $errors = self::identityErrors($user, $email);
        if ($errors !== []) {
            throw new \InvalidArgumentException(implode(' ', $errors));
        }
        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new \InvalidArgumentException('Passwort braucht mindestens ' . self::MIN_PASSWORD_LENGTH . ' Zeichen');
        }
        $this->store(['user' => $user, 'email' => $email, 'hash' => $this->hash($password), 'totp' => '', 'last_step' => 0, 'recovery' => []]);
    }

    /**
     * @param string $name Benutzername oder E-Mail
     * @param string $code TOTP-Code oder Ersatzcode; ohne eingeschaltetes TOTP ohne Bedeutung
     */
    public function attempt(string $name, string $password, string $code, string $ip, int $now): Login
    {
        return $this->locked(fn(): Login => $this->login($name, $password, $code, $ip, $now));
    }

    private function login(string $name, string $password, string $code, string $ip, int $now): Login
    {
        if ($this->throttle->isBlocked($ip, $now)) {
            return Login::Blocked;
        }
        $data = $this->load();
        if ($this->isDefault() && hash_equals(self::DEFAULT_USER, mb_strtolower(trim($name))) && hash_equals(self::DEFAULT_PASSWORD, $password)) {
            $this->throttle->reset($ip);

            return Login::Ok;
        }
        // Immer alles prüfen: Antwort und Laufzeit verraten nicht, ob Name, Passwort oder Code falsch war.
        $nameOk = $data !== null && self::matches($data, $name);
        $passwordOk = $data !== null && password_verify($password, $data['hash']);
        $data = $data === null ? null : $this->redeem($data, $code, $now);

        if ($data === null || !$nameOk || !$passwordOk) {
            $this->throttle->recordFailure($ip, $now);

            return Login::Failed;
        }

        if (password_needs_rehash($data['hash'], $this->algo(), $this->hashOptions)) {
            $data['hash'] = $this->hash($password);
        }
        $this->store($data);
        $this->throttle->reset($ip);

        return Login::Ok;
    }

    /**
     * Neues Passwort vormerken (der TOTP-Schlüssel bleibt). Es gilt erst nach confirmChange() mit dem Code aus der Mail.
     *
     * @return array{0: list<string>, 1: string} [Fehlertexte (leer = vorgemerkt), Code im Klartext für die Mail]
     */
    public function requestPasswordChange(string $current, string $new, string $ip, int $now): array
    {
        return $this->locked(function () use ($current, $new, $ip, $now): array {
            $data = $this->confirm($current, $ip, $now, 'Das aktuelle Passwort stimmt nicht.');
            if (is_string($data)) {
                return [[$data], ''];
            }
            if (mb_strlen($new) < self::MIN_PASSWORD_LENGTH) {
                return [[self::TOO_SHORT], ''];
            }

            return [[], $this->remember('password', ['hash' => $this->hash($new)], $now)];
        });
    }

    /**
     * Benutzername und E-Mail vormerken. Der Code gehört an die bisherige Adresse, sonst ließe sich die Mail-Bestätigung umgehen.
     *
     * @return array{0: list<string>, 1: string} [Fehlertexte (leer = vorgemerkt), Code im Klartext für die Mail]
     */
    public function requestIdentityChange(string $password, string $user, string $email, string $ip, int $now): array
    {
        return $this->locked(function () use ($password, $user, $email, $ip, $now): array {
            $errors = self::identityErrors($user, $email);
            if ($errors !== []) {
                return [$errors, ''];
            }
            $data = $this->confirm($password, $ip, $now);
            if (is_string($data)) {
                return [[$data], ''];
            }

            return [[], $this->remember('identity', ['user' => $user, 'email' => $email], $now)];
        });
    }

    /** @return 'password'|'identity'|null worauf gerade ein Code wartet */
    public function pendingChange(int $now): ?string
    {
        $kind = $this->pending($now)['kind'] ?? null;

        return $kind === 'reset' ? null : $kind;
    }

    public function cancelChange(): void
    {
        if (is_file($this->file . '.pending')) {
            unlink($this->file . '.pending');
        }
    }

    /**
     * Vorgemerkte Änderung mit dem Code aus der Mail übernehmen; falsche Codes zählen wie falsche Passwörter.
     *
     * @return list<string> Fehlertexte, leer = geändert
     */
    public function confirmChange(string $code, string $ip, int $now): array
    {
        return $this->locked(function () use ($code, $ip, $now): array {
            if ($this->throttle->isBlocked($ip, $now)) {
                return [self::BLOCKED];
            }
            $data = $this->load();
            $pending = $this->pending($now);
            if ($data === null || $pending === null) {
                return ['Der Code ist abgelaufen. Bitte die Änderung neu anfordern.'];
            }
            if (!hash_equals($pending['code'], $this->codeHash($code))) {
                $this->throttle->recordFailure($ip, $now);

                return ['Der Code stimmt nicht.'];
            }
            $this->store([
                'user' => $pending['changes']['user'] ?? $data['user'],
                'email' => $pending['changes']['email'] ?? $data['email'],
                'hash' => $pending['changes']['hash'] ?? $data['hash'],
            ] + $data);
            $this->cancelChange();
            $this->throttle->reset($ip);

            return [];
        });
    }

    /**
     * Passwort vor einer heiklen Aktion bestätigen, mit $code auch den zweiten Faktor, falls er eingeschaltet ist.
     *
     * @return string|null Fehlertext, null = stimmt
     */
    public function checkPassword(string $password, string $ip, int $now, ?string $code = null): ?string
    {
        return $this->locked(function () use ($password, $ip, $now, $code): ?string {
            $data = $this->confirm($password, $ip, $now);
            if (is_string($data)) {
                return $data;
            }
            if ($code !== null) {
                $data = $this->redeem($data, $code, $now);
                if ($data === null) {
                    $this->throttle->recordFailure($ip, $now);

                    return 'Der Code aus der App stimmt nicht oder wurde schon benutzt.';
                }
                $this->store($data);
            }

            return null;
        });
    }

    /**
     * Code für „Passwort vergessen“. Begrenzt über alle Absender, damit niemand das Postfach flutet; der Login bleibt davon unberührt.
     *
     * @return string|null Code für die Mail; null = Name unbekannt oder zu oft angefordert (dem Besucher nicht verraten)
     */
    public function requestReset(string $name, string $ip, int $now): ?string
    {
        return $this->locked(function () use ($name, $ip, $now): ?string {
            $data = $this->load();
            if ($data === null || $this->throttle->isBlocked("reset $ip", $now) || $this->throttle->isBlocked('reset', $now)) {
                return null;
            }
            $this->throttle->recordFailure("reset $ip", $now);
            if (!self::matches($data, $name)) {
                return null;
            }
            $this->throttle->recordFailure('reset', $now);

            return $this->remember('reset', [], $now);
        });
    }

    /**
     * Neues Passwort mit dem Code aus „Passwort vergessen“ setzen. Der zweite Faktor bleibt eingeschaltet.
     *
     * @return list<string> Fehlertexte, leer = geändert
     */
    public function resetPassword(string $code, string $new, string $ip, int $now): array
    {
        return $this->locked(function () use ($code, $new, $ip, $now): array {
            // Eigener Zähler: Wer sein Passwort vergessen hat, hat sich am Login meist schon ausgesperrt.
            if ($this->throttle->isBlocked("code $ip", $now)) {
                return [self::BLOCKED];
            }
            if (mb_strlen($new) < self::MIN_PASSWORD_LENGTH) {
                return [self::TOO_SHORT];
            }
            $data = $this->load();
            $pending = $this->pending($now, '.reset');
            if ($data === null || $pending === null || !hash_equals($pending['code'], $this->codeHash($code))) {
                $this->throttle->recordFailure("code $ip", $now);

                return ['Der Code stimmt nicht oder ist abgelaufen.'];
            }
            $this->store(['hash' => $this->hash($new)] + $data);
            unlink($this->file . '.reset');
            $this->throttle->reset($ip);
            $this->throttle->reset("code $ip");

            return [];
        });
    }

    /**
     * @param 'password'|'identity'|'reset' $kind
     * @param array<string, string> $changes
     * @return string Code im Klartext; gespeichert wird nur sein Hash
     */
    private function remember(string $kind, array $changes, int $now): string
    {
        $code = self::randomCode();
        AtomicFile::write($this->file . ($kind === 'reset' ? '.reset' : '.pending'), (string) json_encode([
            'kind' => $kind,
            'changes' => $changes,
            'code' => $this->codeHash($code),
            'expires' => $now + self::CODE_SECONDS,
            'stamp' => $this->stamp(), // ändern sich die Zugangsdaten zwischendurch, verfällt der Code
        ]), 0o600);

        return $code;
    }

    /** @return array{kind: 'password'|'identity'|'reset', changes: array<string, string>, code: string}|null null = nichts vorgemerkt oder abgelaufen */
    private function pending(int $now, string $suffix = '.pending'): ?array
    {
        $raw = is_file($this->file . $suffix) ? file_get_contents($this->file . $suffix) : false;
        $p = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($p) || !in_array($p['kind'] ?? null, $suffix === '.reset' ? ['reset'] : ['password', 'identity'], true) || !is_string($p['code'] ?? null)
            || !is_int($p['expires'] ?? null) || $p['expires'] < $now || ($p['stamp'] ?? null) !== $this->stamp()) {
            return null;
        }

        return ['kind' => $p['kind'], 'changes' => array_filter((array) ($p['changes'] ?? []), is_string(...)), 'code' => $p['code']];
    }

    /** @return array{user: string, email: string} */
    public function identity(): array
    {
        $data = $this->load();

        return ['user' => $data['user'] ?? '', 'email' => $data['email'] ?? ''];
    }

    /** @return list<string> */
    private static function identityErrors(string $user, string $email): array
    {
        $errors = [];
        if (preg_match('/^[A-Za-z0-9._-]{3,40}\z/', $user) !== 1) {
            $errors[] = 'Der Benutzername braucht 3 bis 40 Zeichen: Buchstaben ohne Umlaute, Ziffern, Punkt, Binde- und Unterstrich.';
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'Bitte eine gültige E-Mail-Adresse angeben. Dorthin gehen die Codes zum Bestätigen.';
        }

        return $errors;
    }

    /** @param array{user: string, email: string, hash: string, totp: string, last_step: int, recovery: list<string>} $data */
    private static function matches(array $data, string $name): bool
    {
        $name = mb_strtolower(trim($name));
        $user = hash_equals(mb_strtolower($data['user']), $name);
        $email = hash_equals(mb_strtolower($data['email']), $name);

        return $name !== '' && ($user || $email);
    }

    /** @return bool|null null, solange kein Zugang eingerichtet ist */
    public function totpEnabled(): ?bool
    {
        $data = $this->load();

        return $data === null ? null : $data['totp'] !== '';
    }

    public function recoveryLeft(): int
    {
        return count($this->load()['recovery'] ?? []);
    }

    /** Fingerabdruck der Zugangsdaten. Sitzungen merken ihn sich; ändern sich Name, E-Mail, Passwort oder TOTP, gelten alte Sitzungen nicht mehr. */
    public function stamp(): string
    {
        $data = $this->load();

        return $data === null ? '' : hash('sha256', implode('|', [$data['user'], $data['email'], $data['hash'], $data['totp']]));
    }

    /**
     * Braucht beide Faktoren: Wer nur das Passwort kennt, darf den zweiten nicht abschalten.
     *
     * @return list<string> Fehlertexte, leer = ausgeschaltet
     */
    public function disableTotp(string $password, string $code, string $ip, int $now): array
    {
        return $this->locked(function () use ($password, $code, $ip, $now): array {
            $data = $this->confirm($password, $ip, $now, 'Passwort oder Code stimmt nicht.');
            if (is_string($data)) {
                return [$data];
            }
            if ($this->redeem($data, $code, $now) === null) {
                $this->throttle->recordFailure($ip, $now);

                return ['Passwort oder Code stimmt nicht.'];
            }
            $this->store(['totp' => '', 'last_step' => 0, 'recovery' => []] + $data);
            $this->throttle->reset($ip);

            return [];
        });
    }

    /**
     * Schaltet TOTP erst ein, wenn die App nachweislich passende Codes liefert; sonst sperrt ein Tippfehler den Betreiber aus.
     *
     * @return array{0: list<string>, 1: list<string>} [Fehlertexte (leer = eingeschaltet), Ersatzcodes im Klartext; es gibt sie nur dieses eine Mal]
     */
    public function enableTotp(string $password, string $secret, string $code, string $ip, int $now): array
    {
        return $this->locked(function () use ($password, $secret, $code, $ip, $now): array {
            $data = $this->confirm($password, $ip, $now);
            if (is_string($data)) {
                return [[$data], []];
            }
            $step = Totp::verify($secret, $code, $now);
            if ($step === null) {
                return [['Der Code passt nicht. Bitte den aktuellen Code aus der App eingeben.'], []];
            }
            $codes = [];
            for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
                $codes[] = self::randomCode();
            }
            $this->store(['totp' => $secret, 'last_step' => $step, 'recovery' => array_map($this->codeHash(...), $codes)] + $data);
            $this->throttle->reset($ip);

            return [[], $codes];
        });
    }

    /**
     * Zweiten Faktor prüfen und verbrauchen (der Aufrufer speichert).
     *
     * @param array{user: string, email: string, hash: string, totp: string, last_step: int, recovery: list<string>} $data
     * @return array{user: string, email: string, hash: string, totp: string, last_step: int, recovery: list<string>}|null null = Code falsch oder schon benutzt
     */
    private function redeem(array $data, string $code, int $now): ?array
    {
        if ($data['totp'] === '') {
            return $data;
        }
        $step = Totp::verify($data['totp'], trim($code), $now);
        if ($step !== null) {
            return $step > $data['last_step'] ? ['last_step' => $step] + $data : null;
        }
        $left = array_values(array_diff($data['recovery'], [$this->codeHash($code)]));

        return count($left) < count($data['recovery']) ? ['recovery' => $left] + $data : null;
    }

    /** 60 Bit Zufall, ohne 0/1/8/9 */
    private static function randomCode(): string
    {
        return implode('-', str_split(substr(Totp::generateSecret(), 0, 12), 4));
    }

    /** Schneller Hash genügt: Die Codes sind zufällig, nicht erraten wie ein Passwort. */
    private function codeHash(string $code): string
    {
        return hash('sha256', (string) preg_replace('/[^A-Z2-7]/', '', strtoupper($code)));
    }

    /**
     * Lesen, Prüfen und Speichern am Stück, sonst lösen zwei gleichzeitige Anmeldungen denselben Code ein.
     *
     * @template T
     * @param \Closure(): T $do
     * @return T
     */
    private function locked(\Closure $do): mixed
    {
        if (!is_file($this->file)) {
            return $do();
        }
        $lock = fopen($this->file . '.lock', 'c') ?: throw new \RuntimeException('Sperrdatei nicht öffnbar');
        flock($lock, LOCK_EX);
        try {
            return $do();
        } finally {
            fclose($lock);
        }
    }

    /**
     * Passwort vor einer Änderung am Zugang bestätigen; Fehlversuche zählen wie beim Login.
     *
     * @return array{user: string, email: string, hash: string, totp: string, last_step: int, recovery: list<string>}|string Zugangsdaten oder Fehlertext
     */
    private function confirm(string $password, string $ip, int $now, string $wrong = 'Das Passwort stimmt nicht.'): array|string
    {
        if ($this->throttle->isBlocked($ip, $now)) {
            return self::BLOCKED;
        }
        $data = $this->load();
        if ($data === null) {
            return 'Es ist noch kein eigener Login festgelegt.';
        }
        if (!password_verify($password, $data['hash'])) {
            $this->throttle->recordFailure($ip, $now);

            return $wrong;
        }

        return $data;
    }

    private function algo(): string
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    private function hash(string $password): string
    {
        return password_hash($password, $this->algo(), $this->hashOptions);
    }

    /** @return array{user: string, email: string, hash: string, totp: string, last_step: int, recovery: list<string>}|null */
    private function load(): ?array
    {
        $raw = is_file($this->file) ? file_get_contents($this->file) : false;
        $data = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($data) && is_string($data['user'] ?? null) && is_string($data['email'] ?? null) && is_string($data['hash'] ?? null) && is_string($data['totp'] ?? null) && is_int($data['last_step'] ?? null)
            ? ['user' => $data['user'], 'email' => $data['email'], 'hash' => $data['hash'], 'totp' => $data['totp'], 'last_step' => $data['last_step'], 'recovery' => array_values(array_filter((array) ($data['recovery'] ?? []), is_string(...)))]
            : null;
    }

    /** @param array{user: string, email: string, hash: string, totp: string, last_step: int, recovery: list<string>} $data */
    private function store(array $data): void
    {
        AtomicFile::write($this->file, (string) json_encode($data), 0o600);
    }
}
