<?php

declare(strict_types=1);

namespace Blocc\Models;

use Blocc\Core\AtomicFile;

/**
 * Postfach für den Mailversand (SMTP), im Dashboard eingestellt. Liegt in storage/ mit 0600 und damit weder im Backup noch im Update.
 * Das Postfach-Passwort steht dort lesbar: PHPMailer braucht es im Klartext.
 */
final class MailSettings
{
    /** Beide verschlüsselt: 587 mit STARTTLS, 465 mit TLS von Anfang an. */
    public const PORTS = [587, 465];

    public function __construct(private readonly string $file) {}

    /** @return array{host: string, port: int, user: string, password: string, from: string}|null null = Versand über den Webhoster */
    public function get(): ?array
    {
        $raw = is_file($this->file) ? file_get_contents($this->file) : false;
        $d = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($d) && is_string($d['host'] ?? null) && is_int($d['port'] ?? null) && is_string($d['user'] ?? null) && is_string($d['password'] ?? null) && is_string($d['from'] ?? null)
            ? ['host' => $d['host'], 'port' => $d['port'], 'user' => $d['user'], 'password' => $d['password'], 'from' => $d['from']]
            : null;
    }

    /**
     * @param array<string, string> $input
     * @return array{0: array{host: string, port: int, user: string, password: string, from: string}, 1: array<string, string>} [Werte, Fehlertext je Feld]
     */
    public function check(array $input): array
    {
        $host = strtolower(trim($input['host'] ?? ''));
        $user = trim($input['user'] ?? '');
        $password = $input['password'] ?? '';
        $old = $this->get();
        // Gespeichertes Passwort nur für dasselbe Postfach weiterverwenden, sonst ließe es sich an einen fremden Server schicken.
        if ($password === '' && $old !== null && $old['host'] === $host && $old['user'] === $user) {
            $password = $old['password'];
        }
        $from = trim($input['from'] ?? '') ?: $user;
        $port = (int) ($input['port'] ?? 0);

        return [
            ['host' => $host, 'port' => $port, 'user' => $user, 'password' => $password, 'from' => $from],
            array_filter([
                'host' => preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?\z/', $host) === 1 ? '' : 'Bitte den SMTP-Server angeben, zum Beispiel smtp.example.org.',
                'port' => in_array($port, self::PORTS, true) ? '' : 'Bitte Port 587 oder 465 wählen.',
                'user' => $user !== '' ? '' : 'Bitte den Benutzernamen des Postfachs angeben.',
                'password' => $password !== '' ? '' : 'Bitte das Passwort des Postfachs angeben.',
                'from' => filter_var($from, FILTER_VALIDATE_EMAIL) !== false ? '' : 'Bitte eine gültige E-Mail-Adresse als Absender angeben.',
            ]),
        ];
    }

    /** @param array{host: string, port: int, user: string, password: string, from: string}|null $values null = zurück zum Versand über den Webhoster */
    public function save(?array $values): void
    {
        if ($values === null) {
            is_file($this->file) && unlink($this->file);

            return;
        }
        AtomicFile::write($this->file, (string) json_encode($values), 0o600);
    }
}
