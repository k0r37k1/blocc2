<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Core\Mail;
use PHPUnit\Framework\TestCase;

final class MailTest extends TestCase
{
    public function testBuildsAPlainTextMailFromTheBlogsDomain(): void
    {
        $mail = Mail::build('alex@example.org', 'Code für „Kopfsalat“', "Zeile eins\nüber", 'https://www.example.net/blog');
        $this->assertTrue($mail->preSend());
        $raw = $mail->getSentMIMEMessage();

        $this->assertStringContainsString('noreply@example.net', $raw);
        $this->assertStringContainsString('text/plain; charset=utf-8', $raw);
        $this->assertSame([['alex@example.org', '']], $mail->getToAddresses());
        $this->assertSame('mail', $mail->Mailer);
        $this->assertStringNotContainsString('X-Mailer', $raw);
    }

    public function testLineBreaksInTheSubjectCannotAddHeaders(): void
    {
        $mail = Mail::build('alex@example.org', "Blog\r\nBcc: x@example.org", 'x', 'https://example.org');
        $mail->preSend();

        $this->assertStringNotContainsString("\nBcc:", $mail->getSentMIMEMessage());
    }

    public function testUsesTheMailboxFromTheDashboardEncrypted(): void
    {
        $smtp = ['host' => 'smtp.example.org', 'port' => 587, 'user' => 'konto', 'password' => 'geheim', 'from' => 'blog@example.org'];
        $mail = Mail::build('alex@example.org', 'x', 'x', 'https://example.net', $smtp);

        $this->assertSame(['smtp', 'smtp.example.org', 587, 'tls', true, 'konto'], [$mail->Mailer, $mail->Host, $mail->Port, $mail->SMTPSecure, $mail->SMTPAuth, $mail->Username]);
        $this->assertSame('blog@example.org', $mail->From);
        $this->assertSame('ssl', Mail::build('alex@example.org', 'x', 'x', 'https://example.net', ['port' => 465] + $smtp)->SMTPSecure);
    }

    public function testAFailedDeliveryReturnsTheReasonWithoutThePassword(): void
    {
        $error = Mail::send('alex@example.org', 'x', 'x', 'https://example.net', ['host' => '127.0.0.1', 'port' => 1, 'user' => 'a@example.org', 'password' => 'geheim', 'from' => 'a@example.org']);

        $this->assertNotSame('', (string) $error);
        $this->assertStringNotContainsString('geheim', (string) $error);
    }

    public function testOnLocalhostTheMailLandsInAPrivateFileInsteadOfBeingSent(): void
    {
        $file = sys_get_temp_dir() . '/blocc2-mail-' . bin2hex(random_bytes(4)) . '.txt';

        $this->assertNull(Mail::send('alex@example.org', 'Dein Code', 'ABCD', 'http://localhost', null, $file));
        $this->assertSame("An: alex@example.org\nBetreff: Dein Code\n\nABCD\n", file_get_contents($file));
        $this->assertSame(0o600, fileperms($file) & 0o777);
        unlink($file);
    }
}
