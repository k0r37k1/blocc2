<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Core\Hooks;
use Blocc\Core\Request;
use Blocc\Core\Response;
use Blocc\Core\Session;
use Blocc\Models\Post;
use PHPUnit\Framework\TestCase;

final class HooksTest extends TestCase
{
    public function testWithoutHandlersTheValueIsReturnedUnchanged(): void
    {
        $this->assertSame('x', new Hooks()->apply('head', 'x'));
    }

    public function testHandlersRunInRegistrationOrderAndPassTheValueOn(): void
    {
        $hooks = new Hooks();
        $hooks->on('footer', fn(string $html) => $html . 'A');
        $hooks->on('footer', fn(string $html) => $html . 'B');
        $hooks->on('head', fn(string $html) => 'nie');

        $this->assertSame('xAB', $hooks->apply('footer', 'x'));
    }

    public function testHandlersReceiveTheContext(): void
    {
        $hooks = new Hooks();
        $hooks->on('post_html', fn(string $html, string $slug) => "$html-$slug");

        $this->assertSame('h-a', $hooks->apply('post_html', 'h', 'a'));
    }

    public function testUnknownEventsAreRejectedSoTyposDoNotFailSilently(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Hooks()->on('kopf', fn(string $h) => $h);
    }

    public function testFailingOrWrongTypedHandlersAreSkippedAndReportedWhileOthersStillRun(): void
    {
        $reports = [];
        $hooks = new Hooks(function (string $message) use (&$reports): void {
            $reports[] = $message;
        });
        $hooks->on('head', fn(string $h) => $h . 'A');
        $hooks->on('head', fn(string $h) => throw new \RuntimeException('kaputt'));
        $hooks->on('head', fn(string $h) => 42);
        $hooks->on('head', fn(string $h) => $h . 'B');

        $this->assertSame('AB', $hooks->apply('head', ''));
        $this->assertCount(2, $reports);
        $this->assertStringContainsString('head', $reports[0]);
        $this->assertStringContainsString('kaputt', $reports[0]);
    }

    public function testRoutesAreServedExactlyAndOnlyFromThePathsTheyWereRegisteredFor(): void
    {
        $hooks = new Hooks();
        $hooks->route('/llms.txt', fn(): Response => new Response(200, 'hallo', ['Content-Type' => 'text/plain']));

        $this->assertSame('hallo', $hooks->respond('/llms.txt')?->body);
        $this->assertNull($hooks->respond('/llms.txt/'));
        $this->assertNull($hooks->respond('/anders'));
    }

    public function testRoutesCannotClaimTheAdminOrMalformedPaths(): void
    {
        foreach (['/admin', '/admin/x', 'ohne-slash', '/mit leer', '/a//b', ''] as $path) {
            try {
                new Hooks()->route($path, fn(): Response => new Response(200, ''));
                $this->fail("$path hätte abgelehnt werden müssen");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAFailingRouteIsReportedAndLooksLikeNoRoute(): void
    {
        $log = [];
        $hooks = new Hooks(function (string $m) use (&$log): void {
            $log[] = $m;
        });
        $hooks->route('/kaputt', fn() => throw new \RuntimeException('boom'));
        $hooks->route('/falsch', fn() => 'kein Response');

        $this->assertNull($hooks->respond('/kaputt'));
        $this->assertNull($hooks->respond('/falsch'));
        $this->assertCount(2, $log);
        $this->assertStringContainsString('boom', $log[0]);
    }

    public function testEventsReachEveryListenerEvenWhenOneFails(): void
    {
        $log = [];
        $seen = [];
        $hooks = new Hooks(function (string $m) use (&$log): void {
            $log[] = $m;
        });
        $hooks->on('post_saved', function (Post $p) use (&$seen): void {
            $seen[] = 'a:' . $p->slug;
        });
        $hooks->on('post_saved', fn(Post $p) => throw new \RuntimeException('kaputt'));
        $hooks->on('post_saved', function (Post $p) use (&$seen): void {
            $seen[] = 'c:' . $p->slug;
        });

        $hooks->emit('post_saved', new Post('x', 'X', new \DateTimeImmutable('2026-01-01'), null, [], '', false, ''));

        $this->assertSame(['a:x', 'c:x'], $seen);
        $this->assertCount(1, $log);
    }

    public function testFormsReachTheModuleWithTheRequest(): void
    {
        $hooks = new Hooks(fn(string $m) => null);
        $hooks->form('/gruss', fn(Request $r): Response => new Response(200, 'Hallo ' . $r->post['name']));
        $hooks->form('/kaputt', fn(Request $r) => throw new \RuntimeException('boom'));
        $request = new Request('POST', '/gruss', ['name' => 'Kim'], '', 0, new Session());

        $this->assertSame('Hallo Kim', $hooks->submit('/gruss', $request)?->body);
        $this->assertNull($hooks->submit('/anders', $request));
        $this->assertNull($hooks->respond('/gruss'), 'nur zum Abschicken, nicht zum Aufrufen');
        $this->assertSame(500, $hooks->submit('/kaputt', $request)?->status, 'der Besucher muss merken, dass nichts ankam');
        $this->expectException(\InvalidArgumentException::class);
        $hooks->form('/admin/x', fn(Request $r): Response => new Response(200, ''));
    }

    public function testModulesCanAddADashboardPageWithACounter(): void
    {
        $log = [];
        $hooks = new Hooks(function (string $m) use (&$log): void {
            $log[] = $m;
        });
        $hooks->addPage('notizen', 'Notizen', 'puzzle', fn(Request $r, string $csrf): string => "Seite $csrf", fn(): int => 3);
        $hooks->addPage('kaputt', 'Kaputt', 'puzzle', fn(Request $r, string $csrf): string => '', fn(): int => throw new \RuntimeException('boom'));
        $request = new Request('GET', '/admin/modules/notizen', [], '', 0, new Session());

        $pages = $hooks->pages();
        $this->assertSame(['label' => 'Notizen', 'icon' => 'puzzle', 'count' => 3], $pages['notizen']);
        $this->assertSame(0, $pages['kaputt']['count'], 'ein kaputter Zähler legt das Dashboard nicht lahm');
        $this->assertCount(1, $log);
        $this->assertSame('Seite T', $hooks->page('notizen', $request, 'T'));
        $this->assertNull($hooks->page('fehlt', $request, 'T'));
        $this->expectException(\InvalidArgumentException::class);
        $hooks->addPage('Nicht/Gut', 'x', 'puzzle', fn(): string => '');
    }

    public function testNewExtensionPointsAreKnown(): void
    {
        $hooks = new Hooks();
        foreach (['post_after', 'sidebar', 'post_saved', 'post_moved', 'post_deleted'] as $name) {
            $hooks->on($name, fn() => '');
        }
        $this->addToAssertionCount(1);
    }
}
