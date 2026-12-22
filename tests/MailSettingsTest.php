<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Core\Folder;
use Blocc\Models\MailSettings;
use PHPUnit\Framework\TestCase;

final class MailSettingsTest extends TestCase
{
    private const INPUT = ['host' => ' smtp.example.org ', 'port' => '465', 'user' => 'blog@example.org', 'password' => ' ge heim ', 'from' => ''];

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/blocc2-mail-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        Folder::remove($this->dir);
    }

    private function settings(): MailSettings
    {
        return new MailSettings($this->dir . '/mail.json');
    }

    public function testStoresCheckedValuesPrivatelyAndCanBeSwitchedOff(): void
    {
        $this->assertNull($this->settings()->get());
        [$values, $errors] = $this->settings()->check(self::INPUT);
        $this->assertSame([], $errors);
        $this->settings()->save($values);

        $this->assertSame(['host' => 'smtp.example.org', 'port' => 465, 'user' => 'blog@example.org', 'password' => ' ge heim ', 'from' => 'blog@example.org'], $this->settings()->get());
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->dir . '/mail.json')), -4));

        $this->settings()->save(null);
        $this->assertNull($this->settings()->get());
    }

    public function testNamesEveryWrongField(): void
    {
        [, $errors] = $this->settings()->check(['host' => 'https://x/', 'port' => '25', 'user' => '', 'password' => '', 'from' => 'keine-mail']);

        $this->assertSame(['host', 'port', 'user', 'password', 'from'], array_keys($errors));
        $this->assertArrayHasKey('from', $this->settings()->check(['user' => 'konto123'] + self::INPUT)[1], 'ohne Mail-Adresse als Benutzer braucht es einen Absender');
    }

    public function testAnEmptyPasswordKeepsTheStoredOneOnlyForTheSameMailbox(): void
    {
        $this->settings()->save($this->settings()->check(self::INPUT)[0]);

        $this->assertSame(' ge heim ', $this->settings()->check(['password' => ''] + self::INPUT)[0]['password'] ?? null);
        $this->assertArrayHasKey('password', $this->settings()->check(['password' => '', 'host' => 'smtp.boese.example'] + self::INPUT)[1], 'sonst ginge das Passwort an einen fremden Server');
        $this->assertArrayHasKey('password', $this->settings()->check(['password' => '', 'user' => 'sam@example.org'] + self::INPUT)[1]);
    }
}
