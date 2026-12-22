<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Models\LoginThrottle;
use PHPUnit\Framework\TestCase;

final class LoginThrottleTest extends TestCase
{
    private string $dir;
    private string $file;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/blocc2-throttle-' . bin2hex(random_bytes(4));
        $this->file = $this->dir . '/throttle.json';
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            is_file($f) && unlink($f);
        }
        is_dir($this->dir) && rmdir($this->dir);
    }

    private function throttle(): LoginThrottle
    {
        return new LoginThrottle($this->file, maxAttempts: 3, windowSeconds: 600);
    }

    public function testNotBlockedInitially(): void
    {
        $this->assertFalse($this->throttle()->isBlocked('1.2.3.4', 1000));
    }

    public function testBlockedAfterMaxFailuresWithinWindow(): void
    {
        $t = $this->throttle();
        $t->recordFailure('1.2.3.4', 1000);
        $t->recordFailure('1.2.3.4', 1001);
        $this->assertFalse($t->isBlocked('1.2.3.4', 1002));
        $t->recordFailure('1.2.3.4', 1002);

        $this->assertTrue($t->isBlocked('1.2.3.4', 1003));
    }

    public function testBlockEndsWhenFailuresLeaveTheWindow(): void
    {
        $t = $this->throttle();
        foreach ([1000, 1001, 1002] as $time) {
            $t->recordFailure('1.2.3.4', $time);
        }

        $this->assertTrue($t->isBlocked('1.2.3.4', 1599));
        $this->assertFalse($t->isBlocked('1.2.3.4', 1603), 'älteste Fehlversuche sind aus dem Fenster');
    }

    public function testKeysAreIndependentAndResetClears(): void
    {
        $t = $this->throttle();
        foreach ([1000, 1001, 1002] as $time) {
            $t->recordFailure('a', $time);
        }

        $this->assertTrue($t->isBlocked('a', 1003));
        $this->assertFalse($t->isBlocked('b', 1003));
        $t->reset('a');
        $this->assertFalse($t->isBlocked('a', 1003));
    }

    public function testStoresOnlyAHashOfTheKeyAndKeepsTheFilePrivate(): void
    {
        $this->throttle()->recordFailure('203.0.113.7', 1000);

        $this->assertStringNotContainsString('203.0.113.7', (string) file_get_contents($this->file));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->file)), -4));
    }

    public function testExpiredEntriesArePrunedAndCorruptFileIsTreatedAsEmpty(): void
    {
        $t = $this->throttle();
        $t->recordFailure('alt', 1000);
        $t->recordFailure('neu', 5000);

        $this->assertCount(1, json_decode((string) file_get_contents($this->file), true));

        file_put_contents($this->file, '{kaputt');
        $this->assertFalse($t->isBlocked('neu', 5001));
        $t->recordFailure('neu', 5002);
        $this->assertFalse($t->isBlocked('neu', 5003));
    }

    public function testIpv6CountsPerNetworkBecauseEveryoneHasManyAddresses(): void
    {
        $this->assertSame('1.2.3.4', LoginThrottle::client('1.2.3.4'));
        $this->assertSame('1.2.3.4', LoginThrottle::client('::ffff:1.2.3.4'));
        $this->assertSame(LoginThrottle::client('2001:db8:1:2::1'), LoginThrottle::client('2001:db8:1:2:ffff::9'));
        $this->assertNotSame(LoginThrottle::client('2001:db8:1:2::1'), LoginThrottle::client('2001:db8:1:3::1'));
        $this->assertSame('', LoginThrottle::client(''));
    }

    public function testWithoutAPlaceForTheCounterItFailsInsteadOfLettingEveryoneTry(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'blocc2-throttle');
        try {
            @new LoginThrottle("$file/unter/throttle.json", 3, 600)->recordFailure('1.1.1.1', 1_800_000_000);
            $this->fail('sollte scheitern');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('nicht anlegbar', $e->getMessage());
        } finally {
            unlink($file);
        }
    }
}
