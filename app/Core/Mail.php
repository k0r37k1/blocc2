<?php

declare(strict_types=1);

namespace Blocc\Core;

use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\PHPMailer;

/** Kurze Textmails mit PHPMailer: über das Postfach aus dem Dashboard, sonst über mail() des Webhosters. */
final class Mail
{
    /** @param array{host: string, port: int, user: string, password: string, from: string}|null $smtp */
    public static function build(string $to, string $subject, string $text, string $siteUrl, ?array $smtp = null): PHPMailer
    {
        $mail = new PHPMailer(true);
        $mail->setLanguage('de');
        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->XMailer = null; // keine Versionsangabe nach außen
        $mail->Timeout = 10;
        if ($smtp !== null) {
            $mail->isSMTP();
            $mail->Host = $smtp['host'];
            $mail->Port = $smtp['port'];
            $mail->SMTPSecure = $smtp['port'] === 465 ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
            $mail->SMTPAuth = true;
            $mail->Username = $smtp['user'];
            $mail->Password = $smtp['password'];
        }
        $mail->setFrom($smtp['from'] ?? 'noreply@' . preg_replace('/^www\./', '', parse_url($siteUrl, PHP_URL_HOST) ?: 'localhost'));
        $mail->addAddress($to);
        $mail->addCustomHeader('Auto-Submitted', 'auto-generated');
        $mail->Subject = $subject;
        $mail->Body = $text;

        return $mail;
    }

    /**
     * @param array{host: string, port: int, user: string, password: string, from: string}|null $smtp
     * @param string|null $localFile ohne Postfach auf localhost: nimmt die Mail auf, statt sie zu verschicken
     * @return string|null Fehlertext, null = verschickt
     */
    public static function send(string $to, string $subject, string $text, string $siteUrl, ?array $smtp = null, ?string $localFile = null): ?string
    {
        if ($smtp === null && $localFile !== null) {
            AtomicFile::write($localFile, "An: $to\nBetreff: $subject\n\n$text\n", 0o600);

            return null;
        }
        try {
            self::build($to, $subject, $text, $siteUrl, $smtp)->send();

            return null;
        } catch (Exception $e) {
            error_log('Mail nicht verschickt: ' . $e->getMessage());

            return trim(strip_tags($e->getMessage()));
        }
    }
}
