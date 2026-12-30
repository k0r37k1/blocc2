<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Core\Folder;
use Blocc\Models\ErrorLog;
use PHPUnit\Framework\TestCase;

final class ErrorLogTest extends TestCase
{
    private string $root;
    private ErrorLog $log;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/blocc2-errors-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/app', 0o777, true);
        file_put_contents($this->root . '/app/A.php', "eins\nzwei\ndrei\nvier\nfünf\nsechs\nsieben\n");
        $this->log = new ErrorLog($this->root);
    }

    protected function tearDown(): void
    {
        Folder::remove($this->root);
    }

    private function add(string $message = 'Kaputt', int $line = 4, int $now = 100, string $source = 'php', string $file = '/app/A.php'): string
    {
        return $this->log->add($source, 'RuntimeException', $message, ($source === 'js' ? '' : $this->root) . $file, $line, 'GET /blog/a', $now);
    }

    public function testTheSamePlaceIsOneErrorEvenWithAnotherMessage(): void
    {
        $this->assertSame('new', $this->add('Beitrag 1 fehlt'));
        $this->assertSame('known', $this->add('Beitrag 2 fehlt', now: 200));
        $this->assertSame('new', $this->add(line: 5));

        $first = $this->log->all()[0];
        $this->assertSame([2, 100, 200, 'app/A.php', 4, 'Beitrag 2 fehlt'], [$first['count'], $first['first'], $first['last'], $first['file'], $first['line'], $first['message']]);
    }

    public function testAResolvedErrorThatComesBackIsReportedAgain(): void
    {
        $this->add();
        $this->log->resolve($this->log->all()[0]['id']);
        $this->assertSame(0, $this->log->open());
        $this->assertSame('back', $this->add(now: 300));
        $this->assertSame(1, $this->log->open());
    }

    public function testPathsAddressesAndSecretsStayOut(): void
    {
        $this->add("Fehler in {$this->root}/x für kim@example.org\nmit " . str_repeat('a', 2000));
        $message = $this->log->all()[0]['message'];
        $this->assertStringNotContainsString($this->root, $message);
        $this->assertStringNotContainsString('kim@example.org', $message);
        $this->assertStringNotContainsString("\n", $message);
        $this->assertLessThanOrEqual(500, mb_strlen($message));
    }

    public function testCodeAroundTheErrorIsShownButNeverConfigOrForeignPaths(): void
    {
        $this->assertSame([2 => 'zwei', 3 => 'drei', 4 => 'vier', 5 => 'fünf', 6 => 'sechs'], $this->log->code('app/A.php', 4));
        mkdir($this->root . '/config');
        file_put_contents($this->root . '/config/local.php', 'geheim');
        $this->assertSame([], $this->log->code('config/local.php', 1));
        $this->assertSame([], $this->log->code('app/../config/local.php', 1));
        $this->assertSame([], $this->log->code('app/fehlt.php', 1));
    }

    public function testVisitorsCannotPushServerErrorsOutWithInventedOnes(): void
    {
        $this->add();
        for ($i = 0; $i < 60; $i++) {
            $this->add(line: $i, source: 'js', file: "/assets/x$i.js", now: 200 + $i);
        }
        $php = array_filter($this->log->all(), fn(array $e): bool => $e['source'] === 'php');
        $this->assertCount(1, $php);
        $this->assertLessThanOrEqual(31, count($this->log->all()));
    }

    public function testOldErrorsDisappear(): void
    {
        $this->add(now: 100);
        $this->log->prune(100 + 91 * 86400);
        $this->assertSame([], $this->log->all());
    }

    public function testInventedErrorsNeverPushOutEvenOneServerError(): void
    {
        for ($i = 1; $i <= 100; $i++) {
            $this->add(line: $i, now: 100 + $i);
        }
        $this->add(line: 1, source: 'js', file: '/assets/x.js', now: 900);
        $this->assertCount(100, array_filter($this->log->all(), fn(array $e): bool => $e['source'] === 'php'));
    }

    public function testAnErrorWhoseIdHasOnlyDigitsIsStillOneError(): void
    {
        $line = 1;
        while (!ctype_digit(substr(hash('sha256', "php|RuntimeException|app/x.php|$line"), 0, 12))) {
            $line++;
        }
        $this->add(line: $line, file: '/app/x.php');
        $this->assertSame('known', $this->add(line: $line, file: '/app/x.php', now: 200));
        $id = $this->log->all()[0]['id'];
        $this->log->resolve($id);
        $this->assertSame(0, $this->log->open());
    }

    public function testAddHandsBackTheErrorItJustStored(): void
    {
        $this->add(line: 1, now: 500);
        $this->log->add('php', 'RuntimeException', 'der andere', $this->root . '/app/y.php', 2, 'GET /', 400, $entry);
        $this->assertSame('der andere', $entry['message'] ?? null);
    }
}
