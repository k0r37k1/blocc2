<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Core\Folder;
use Blocc\Core\Response;
use Blocc\Models\Security;
use PHPUnit\Framework\TestCase;

final class SecurityTest extends TestCase
{
    private const NOW = 1_800_000_000;
    private string $root;
    /** @var list<array{string, string}> */
    private array $mails = [];
    private ?string $mailError = null;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/blocc2-security-' . bin2hex(random_bytes(4));
        foreach (['app', 'config', 'content', 'modules', 'storage', 'themes', 'vendor', 'public/uploads'] as $dir) {
            mkdir("$this->root/$dir", 0o755, true);
        }
        mkdir($this->root . '/tests'); // Entwicklungsordner: ohne Dateiprüfung
    }

    protected function tearDown(): void
    {
        Folder::remove($this->root);
    }

    private function security(): Security
    {
        return new Security($this->root, TestKey::public());
    }

    private function deliver(int $now = self::NOW): void
    {
        $this->security()->deliver(function (string $subject, string $text): ?string {
            $this->mails[] = [$subject, $text];

            return $this->mailError;
        }, $now);
    }

    private function visit(string $uri, int $status = 404, string $ip = '203.0.113.77', int $now = self::NOW, bool $foreign = false): Response
    {
        return $this->security()->guard($uri, $ip, $now, $foreign, fn(): Response => new Response($status, 'Seite'));
    }

    public function testThreeAttacksBlockTheAddressForAnHourAndNobodyElse(): void
    {
        $this->assertSame(404, $this->visit('/.env')->status);
        $this->visit('/wp-login.php');
        $this->visit('/.git/config');
        $this->assertSame(403, $this->visit('/', 200)->status);
        $this->assertSame(200, $this->visit('/', 200, '198.51.100.1')->status);
        $this->assertSame(200, $this->visit('/', 200, now: self::NOW + 3601)->status);
        $this->assertSame(1, $this->security()->blocked(self::NOW));

        $this->security()->unblock();
        $this->assertSame(200, $this->visit('/', 200)->status);
    }

    public function testTheBlockLastsAnHourFromTheThirdAttackOn(): void
    {
        $this->visit('/.env');
        $this->visit('/.env', now: self::NOW + 1800);
        $this->visit('/.env', now: self::NOW + 3599);
        $this->assertSame(403, $this->visit('/', 200, now: self::NOW + 7100)->status);
        $this->assertSame(200, $this->visit('/', 200, now: self::NOW + 7200)->status);
    }

    public function testAForgedProxyHeaderDoesNotLiftTheBlock(): void
    {
        $guard = fn(bool $forwarded, string $uri): int => new Security($this->root, TestKey::public(), forwarded: $forwarded)->guard($uri, '203.0.113.77', self::NOW, false, fn(): Response => new Response(404, ''))->status;
        $login = fn(bool $forwarded) => new Security($this->root, TestKey::public(), forwarded: $forwarded)->loggedIn('198.51.100.1', 'Firefox', self::NOW);

        $login(false); // der Betreiber kam ohne Proxy: Der Kopf eines Besuchers ist erfunden
        for ($i = 0; $i < 3; $i++) {
            $guard(true, '/.env');
        }
        $this->assertSame(403, $guard(true, '/'));

        $login(true); // jetzt steht wirklich ein Proxy davor
        $this->assertSame(404, $guard(true, '/'));
        $this->assertSame(404, $guard(false, '/'));
    }

    public function testForeignWebsitesCannotLockVisitorsOut(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->visit('/.env', foreign: true);
        }
        $this->assertSame(5, $this->security()->events()[0]['count'], 'im Protokoll steht es trotzdem');
        $this->assertSame(200, $this->visit('/', 200)->status);
    }

    public function testAnAttackWithACleverAddressNeverReachesTheBlog(): void
    {
        $this->assertSame(400, $this->visit('/?x=../../config/local.php', 200)->status);
    }

    public function testTheLogShortensAddressesCountsRepeatsAndForgets(): void
    {
        $this->visit('/.env');
        $this->visit('/.env', now: self::NOW + 5);
        $this->visit('/.env', ip: '20010db812345678/64');
        $log = $this->security()->events();
        $this->assertCount(2, $log);
        $this->assertSame('2001:0db8:1234::', $log[0]['ip']);
        $this->assertSame(['203.0.113.0', 2, 'probe'], [$log[1]['ip'], $log[1]['count'], $log[1]['kind']]);

        $this->security()->daily(self::NOW + 8 * 86400);
        $this->assertSame(['', ''], array_column($this->security()->events(), 'ip'));
        $this->security()->daily(self::NOW + 91 * 86400);
        $this->assertSame([], $this->security()->events());
    }

    public function testTheLogStaysSmallAndNeverContainsWhatWasSent(): void
    {
        for ($i = 0; $i < 320; $i++) {
            $this->security()->log('probe', "/x$i\n", "203.0.$i.1", self::NOW);
        }
        $this->assertCount(300, $this->security()->events());
        $this->security()->log('probe', '/a?token=geheim', '203.0.113.1', self::NOW);
        $this->assertSame('/a', $this->security()->events()[0]['text']);
    }

    public function testErrorsAreMailedOnceAndAgainWhenTheyComeBack(): void
    {
        $this->security()->error(new \RuntimeException('Kaputt'), 'GET /', self::NOW);
        $this->security()->error($e = new \RuntimeException('Kaputt'), 'GET /', self::NOW);
        $this->security()->error($e, 'GET /', self::NOW);
        $this->deliver();
        $this->assertCount(2, $this->mails, 'zwei Codestellen, zwei Mails');
        $this->assertStringContainsString('Fehler', $this->mails[0][0]);

        $this->mails = [];
        $this->security()->errors->resolve($this->security()->errors->all()[0]['id']);
        $this->security()->error($e, 'GET /', self::NOW);
        $this->deliver();
        $this->assertCount(1, $this->mails);
        $this->assertStringContainsString('wieder', $this->mails[0][1]);
    }

    public function testErrorsFromBrowsersAreNeverMailed(): void
    {
        $this->security()->browserError('TypeError: x is undefined', 'https://example.org/assets/ui.js?v=1', 12, '/blog/a', '203.0.113.1', self::NOW);
        $this->deliver();
        $this->assertSame([], $this->mails);
        $this->assertSame(['/assets/ui.js', 12], [$this->security()->errors->all()[0]['file'], $this->security()->errors->all()[0]['line']]);
    }

    public function testBrowserErrorsAreLimitedPerAddress(): void
    {
        for ($i = 1; $i <= 25; $i++) {
            $this->security()->browserError('x', '/assets/ui.js', $i, '/', '203.0.113.1', self::NOW);
        }
        $this->assertCount(10, $this->security()->errors->all());
    }

    public function testAFailedMailIsTriedAgainLaterAndNeverMoreThanTenADay(): void
    {
        $this->security()->alert('A', 'a', self::NOW);
        $this->mailError = 'geht nicht';
        $this->deliver();
        $this->deliver();
        $this->assertCount(1, $this->mails, 'nicht bei jedem Aufruf neu versuchen');
        $this->mailError = null;
        $this->deliver(self::NOW + 3601);
        $this->deliver(self::NOW + 3602);
        $this->assertCount(2, $this->mails);

        $this->mails = [];
        for ($i = 0; $i < 15; $i++) {
            $this->security()->alert("B$i", 'b', self::NOW + 100000);
        }
        for ($i = 0; $i < 15; $i++) {
            $this->deliver(self::NOW + 100000 + $i);
        }
        $this->assertCount(10, $this->mails);
    }

    public function testOnlyAnUnknownDeviceTriggersAMail(): void
    {
        $firefox = 'Mozilla/5.0 (Macintosh) Firefox/140.0';
        $this->security()->loggedIn('203.0.113.7', $firefox, self::NOW);
        $this->deliver();
        $this->assertSame([], $this->mails, 'das erste Gerät ist der Betreiber selbst');

        $this->security()->loggedIn('203.0.200.9', 'Mozilla/5.0 (Macintosh) Firefox/141.0', self::NOW);
        $this->deliver();
        $this->assertSame([], $this->mails, 'neue Browser-Version und Adresse aus demselben Netz');

        $this->security()->loggedIn('198.51.100.1', $firefox, self::NOW);
        $this->security()->loggedIn('198.51.100.1', $firefox, self::NOW);
        $this->deliver();
        $this->assertCount(1, $this->mails);
        $this->assertStringContainsString('198.51.100.0', $this->mails[0][1]);
    }

    public function testUsingTheDecoyLoginMeansSomeoneReadTheFiles(): void
    {
        $this->security()->daily(self::NOW);
        preg_match('/^Passwort: (\S+)$/m', (string) file_get_contents($this->root . '/storage/zugangsdaten.txt'), $m);
        $this->assertFalse($this->security()->decoy('redaktion', 'falsch', '203.0.113.1', self::NOW));
        $this->assertTrue($this->security()->decoy('redaktion', $m[1], '203.0.113.1', self::NOW));
        $this->deliver();
        $this->assertStringContainsString('Dateien', $this->mails[0][1]);
        $this->assertSame(403, $this->visit('/', 200, '203.0.113.1')->status, 'sofort gesperrt');
    }

    public function testTheDecoyMailsOnceADaySoOtherWarningsStillFit(): void
    {
        $this->security()->protect();
        preg_match('/Passwort: (\S+)/', (string) file_get_contents($this->root . '/storage/zugangsdaten.txt'), $m);
        for ($i = 0; $i < 30; $i++) {
            $this->assertTrue($this->security()->decoy('redaktion', $m[1], '203.0.113.' . $i, self::NOW + $i));
        }
        $this->security()->backupTaken('203.0.113.1', self::NOW + 40);
        $this->deliver(self::NOW + 50);
        $this->assertCount(2, $this->mails);

        $this->security()->decoy('redaktion', $m[1], '203.0.113.1', self::NOW + 86500);
        $this->deliver(self::NOW + 86500);
        $this->assertCount(3, $this->mails);
    }

    public function testAMailIsKeptWhenSendingCrashes(): void
    {
        $this->security()->alert('Wichtig', 'Text', self::NOW);
        $this->security()->deliver(fn(): ?string => throw new \RuntimeException('kaputt'), self::NOW);
        $this->deliver(self::NOW + 3601);
        $this->assertCount(1, $this->mails);
    }

    public function testFoldersAreLockedButPagesWithTheSameNameStillWork(): void
    {
        file_put_contents($this->root . '/storage/.htaccess', 'eigene Regel');
        file_put_contents($this->root . '/public/uploads/.htaccess', (string) file_get_contents(__DIR__ . '/fixtures/uploads-1.1.4.htaccess'));
        $this->security()->daily(self::NOW);
        foreach (['app', 'config', 'content', 'modules', 'themes', 'vendor'] as $dir) {
            $this->assertStringContainsString('Require all denied', (string) file_get_contents("$this->root/$dir/.htaccess"));
            $this->assertStringContainsString('<FilesMatch', (string) file_get_contents("$this->root/$dir/.htaccess"));
        }
        $this->assertSame('eigene Regel', file_get_contents($this->root . '/storage/.htaccess'));
        $this->assertFileEquals(__DIR__ . '/../public/uploads/.htaccess', $this->root . '/public/uploads/.htaccess');
        $this->assertSame(Security::PROBE, file_get_contents($this->root . '/content/probe.txt'));

        file_put_contents($this->root . '/public/uploads/.htaccess', 'selbst geändert');
        $this->security()->daily(self::NOW + 90000);
        $this->assertSame('selbst geändert', file_get_contents($this->root . '/public/uploads/.htaccess'));
    }

    public function testTheDailyRunHappensOncePerDay(): void
    {
        $this->assertTrue($this->security()->daily(self::NOW));
        $this->assertFalse($this->security()->daily(self::NOW + 100));
        $this->assertTrue($this->security()->daily(self::NOW + 86401));
    }

    public function testNewFindingsAreMailedOnce(): void
    {
        rmdir($this->root . '/tests');
        file_put_contents($this->root . '/version.json', 'v');
        file_put_contents($this->root . '/app/dateien.txt', TestKey::sign(['version.json' => 'v']));
        file_put_contents($this->root . '/public/uploads/shell.php', 'x');
        $this->security()->daily(self::NOW);
        $this->security()->daily(self::NOW + 90000);
        $this->deliver();
        $this->deliver(self::NOW + 90000);
        $this->assertCount(1, $this->mails);
        $this->assertStringContainsString('public/uploads/shell.php', $this->mails[0][1]);
    }

    public function testBlockedAttacksAreSummedUpAtMostOnceAWeek(): void
    {
        for ($day = 0; $day < 6; $day++) {
            foreach (['/.env', '/.git/config', '/wp-login.php'] as $uri) {
                $this->visit($uri, now: self::NOW + $day * 86400);
            }
            $this->security()->daily(self::NOW + $day * 86400 + 10);
            $this->deliver(self::NOW + $day * 86400 + 20);
        }
        $this->assertCount(1, $this->mails);
        $this->assertStringContainsString('abgewehrt', $this->mails[0][0]);
    }

    public function testAnUnwritableStorageNeverBreaksThePage(): void
    {
        Folder::remove($this->root . '/storage');
        file_put_contents($this->root . '/storage', 'Datei statt Ordner');
        $this->assertSame(404, $this->visit('/.env')->status);
        $this->security()->error(new \RuntimeException('x'), '', self::NOW);
        $this->security()->loggedIn('203.0.113.1', 'x', self::NOW);
        $this->addToAssertionCount(1);
        unlink($this->root . '/storage');
        mkdir($this->root . '/storage');
    }

    public function testLocksCreatedAfterTheFirstCheckAreNoFinding(): void
    {
        rmdir($this->root . '/tests');
        $this->security()->findings();
        $this->security()->protect();
        $this->assertSame(['app/dateien.txt'], array_column($this->security()->findings(), 'path'));
    }

    public function testTheMenuCountsOpenErrorsAndFindings(): void
    {
        $this->assertSame(0, $this->security()->open());
        rmdir($this->root . '/tests');
        $this->security()->findings();
        $this->security()->report('php', 'X', 'x', '/a.php', 1, '', self::NOW);
        $this->assertSame(2, $this->security()->open());
    }

    public function testBehindAProxyAttacksAreLoggedButNobodyIsBlocked(): void
    {
        $security = new Security($this->root, TestKey::public(), blocking: false);
        for ($i = 0; $i < 4; $i++) {
            $security->guard('/.env', '10.0.0.1', self::NOW, false, fn(): Response => new Response(404, ''));
        }
        $this->assertSame(200, $security->guard('/', '10.0.0.1', self::NOW, false, fn(): Response => new Response(200, ''))->status);
        $this->assertSame(4, $security->events()[0]['count']);
    }

    public function testSwitchedOffMailsStayAwayButImportantOnesAlwaysCome(): void
    {
        $this->security()->setMails(errors: false, digest: false);
        $this->security()->error(new \RuntimeException('Kaputt'), 'GET /', self::NOW);
        foreach (['/.env', '/.git/config', '/wp-login.php'] as $uri) {
            $this->visit($uri);
        }
        $this->security()->daily(self::NOW + 10);
        $this->deliver();
        $this->assertSame([], $this->mails);
        $this->assertSame(1, $this->security()->errors->open(), 'im Dashboard steht der Fehler trotzdem');

        $this->security()->backupTaken('203.0.113.1', self::NOW);
        $this->deliver();
        $this->assertCount(1, $this->mails);
    }

    public function testTheDailyRunWaitsWhenItCannotRememberThatItRan(): void
    {
        mkdir($this->root . '/storage/security/state.json', 0o755, true); // Schreiben scheitert
        $this->assertFalse($this->security()->daily(self::NOW));
        $this->assertFileDoesNotExist($this->root . '/content/probe.txt');
    }
}
