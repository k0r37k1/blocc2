<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Controllers\Admin\Context;
use Blocc\Controllers\AdminController;
use Blocc\Controllers\BlogController;
use Blocc\Core\Kernel;
use Blocc\Core\PageCache;
use Blocc\Core\Request;
use Blocc\Core\Session;
use Blocc\Models\Auth;
use Blocc\Models\Backup;
use Blocc\Models\CustomCode;
use Blocc\Models\LoginThrottle;
use Blocc\Models\Media;
use Blocc\Models\PageRepository;
use Blocc\Models\PostRepository;
use Blocc\Models\Settings;
use Blocc\Views\Markdown;
use Blocc\Views\Templates;
use PHPUnit\Framework\TestCase;

final class KernelTest extends TestCase
{
    private string $tmp;
    private int $built = 0;
    private string $now = '2026-12-21';

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/blocc2-kernel-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/posts/a', 0o777, true);
        file_put_contents($this->tmp . '/posts/a/post.md', "---\ntitle: Hallo\ndate: 2026-12-01\n---\nText");
        $this->built = 0;
    }

    protected function tearDown(): void
    {
        $rm = static function (string $d) use (&$rm): void {
            foreach (glob("$d/{,.}*", GLOB_BRACE) ?: [] as $f) {
                if (!in_array(basename($f), ['.', '..'], true)) {
                    is_dir($f) ? $rm($f) : unlink($f);
                }
            }
            rmdir($d);
        };
        $rm($this->tmp);
    }

    private function kernel(bool $cache = true, ?\Closure $factory = null, ?\Blocc\Core\Hooks $hooks = null): Kernel
    {
        $factory ??= function () use ($hooks): BlogController {
            $this->built++;
            $latte = \Blocc\Views\Templates::engine(__DIR__ . '/../themes/classic', $this->tmp . '/latte', autoRefresh: true);

            return new BlogController(
                new PostRepository($this->tmp . '/posts', new \DateTimeImmutable($this->now)),
                new PageRepository($this->tmp . '/static'),
                new Media($this->tmp . '/uploads'),
                new Markdown('example.org'),
                $latte,
                ['title' => 'Kopfsalat', 'tagline' => 'x', 'url' => 'https://example.org', 'lang' => 'de', 'per_page' => 10, 'theme' => 'system', 'accent' => '#075985', 'accent_dark' => '#7dd3fc', 'footer_text' => '', 'contact_email' => '', 'author' => '', 'bio' => '', 'avatar' => '', 'logo' => '', 'logo_dark' => '', 'website' => '', 'github' => '', 'linkedin' => '', 'x' => '', 'youtube' => '', 'instagram' => '', 'discord' => '', 'toc_min' => 3, 'related_count' => 3, 'reading_time' => true, 'sidebar' => 'right', 'reading_width' => 70, 'font_size' => 18, 'body_font' => 'serif', 'show_search' => true],
                hooks: $hooks ?? new \Blocc\Core\Hooks(),
            );
        };

        return new Kernel(new PageCache($this->tmp . '/pages', fn(): int => (int) strtotime($this->now)), $factory, $cache);
    }

    public function testSecondRequestIsServedFromCacheWithoutBuildingTheApp(): void
    {
        $kernel = $this->kernel();
        $first = $kernel->handle('GET', '/blog/a');
        $second = $kernel->handle('GET', '/blog/a');

        $this->assertSame(1, $this->built);
        $this->assertSame($first->body, $second->body);
        $this->assertSame(200, $second->status);
        $this->assertSame('text/html; charset=utf-8', $second->headers['Content-Type']);
    }

    public function testPostReachesOnlyFormsOfModulesAndIsNeverCached(): void
    {
        $hooks = new \Blocc\Core\Hooks();
        $hooks->form('/gruss', fn(Request $r) => new \Blocc\Core\Response(200, 'Hallo ' . $r->post['name'], ['Content-Type' => 'text/html; charset=utf-8']));
        $kernel = $this->kernel(hooks: $hooks);
        $form = new Request('POST', '/gruss', ['name' => 'Kim'], '', 0, new Session());

        $this->assertSame('Hallo Kim', $kernel->handle('POST', '/gruss', form: $form)->body);
        $this->assertSame(404, $kernel->handle('GET', '/gruss')->status);
        $this->assertSame(405, $kernel->handle('POST', '/', form: $form)->status);
        $this->assertSame(405, $kernel->handle('POST', '/gruss')->status, 'von einer fremden Website: index.php reicht kein Formular durch');
    }

    public function testCacheCanBeDisabled(): void
    {
        $kernel = $this->kernel(cache: false);
        $kernel->handle('GET', '/');
        $kernel->handle('GET', '/');

        $this->assertSame(2, $this->built);
        $this->assertDirectoryDoesNotExist($this->tmp . '/pages');
    }

    public function testNotFoundIsNeverCached(): void
    {
        $kernel = $this->kernel();
        $kernel->handle('GET', '/blog/gibt-es-nicht');
        $kernel->handle('GET', '/blog/gibt-es-nicht');

        $this->assertSame(2, $this->built);
        $this->assertDirectoryDoesNotExist($this->tmp . '/pages');
    }

    public function testFeedKeepsItsContentTypeFromCache(): void
    {
        $kernel = $this->kernel();
        $kernel->handle('GET', '/feed');

        $this->assertSame('application/atom+xml; charset=utf-8', $kernel->handle('GET', '/feed')->headers['Content-Type']);
        $this->assertSame('application/xml; charset=utf-8', $kernel->handle('GET', '/sitemap.xml')->headers['Content-Type']);
        $this->assertSame('application/xml; charset=utf-8', $kernel->handle('GET', '/sitemap.xml')->headers['Content-Type']);
    }

    public function testModuleAddressesKeepTheirOwnContentType(): void
    {
        $hooks = new \Blocc\Core\Hooks();
        $hooks->route('/llms.txt', fn() => new \Blocc\Core\Response(200, 'Hallo', ['Content-Type' => 'text/plain; charset=utf-8']));
        $kernel = $this->kernel(hooks: $hooks);
        $kernel->handle('GET', '/llms.txt');

        $this->assertSame('text/plain; charset=utf-8', $kernel->handle('GET', '/llms.txt')->headers['Content-Type']);
    }

    public function testEveryScheduledPostAppearsOnTimeWithoutAnAdminVisit(): void
    {
        foreach (['b' => '2026-12-22 10:00', 'c' => '2026-12-23 10:00'] as $slug => $date) {
            mkdir("$this->tmp/posts/$slug");
            file_put_contents("$this->tmp/posts/$slug/post.md", "---\ntitle: T\ndate: $date\n---\nText");
        }
        $kernel = $this->kernel();
        $this->assertStringNotContainsString('/blog/b"', $kernel->handle('GET', '/')->body);

        $this->now = '2026-12-22 11:00';
        $this->assertStringContainsString('/blog/b"', $kernel->handle('GET', '/')->body);
        $this->now = '2026-12-23 11:00';
        $this->assertStringContainsString('/blog/c"', $kernel->handle('GET', '/')->body);
    }

    public function testNotModifiedAlsoWorksWithTheEtagApacheChangesWhenCompressing(): void
    {
        $kernel = $this->kernel();
        $etag = $kernel->handle('GET', '/')->headers['ETag'];

        foreach (['W/' . $etag, substr($etag, 0, -1) . '-gzip"', '"x", ' . $etag] as $sent) {
            $this->assertSame(304, $kernel->handle('GET', '/', ifNoneMatch: $sent)->status, $sent);
        }
    }

    public function testAdminAddressWithTrailingSlashRedirects(): void
    {
        $res = $this->adminKernel()->admin(new Request('GET', '/admin/', [], '1.1.1.1', time(), new Session()));

        $this->assertSame(301, $res->status);
        $this->assertSame('/admin', $res->headers['Location']);
    }

    public function testEtagAndNotModified(): void
    {
        $kernel = $this->kernel();
        $etag = $kernel->handle('GET', '/')->headers['ETag'];

        $this->assertMatchesRegularExpression('/^"[a-f0-9]{32}"$/', $etag);
        $res = $kernel->handle('GET', '/', ifNoneMatch: $etag);
        $this->assertSame(304, $res->status);
        $this->assertSame('', $res->body);
        $this->assertSame(200, $kernel->handle('GET', '/', ifNoneMatch: '"anderer"')->status);
    }

    public function testSecurityHeadersOnMissHitAndNotFound(): void
    {
        $kernel = $this->kernel();

        foreach ([$kernel->handle('GET', '/'), $kernel->handle('GET', '/'), $kernel->handle('GET', '/nix/nix/nix')] as $res) {
            $this->assertSame('nosniff', $res->headers['X-Content-Type-Options']);
            $this->assertSame('strict-origin-when-cross-origin', $res->headers['Referrer-Policy']);
            $csp = $res->headers['Content-Security-Policy'];
            $this->assertStringContainsString("default-src 'self'", $csp);
            $this->assertStringContainsString("style-src-attr 'unsafe-inline'", $csp);
            $this->assertStringContainsString("frame-ancestors 'none'", $csp);
            $this->assertStringNotContainsString('script-src', str_replace("default-src 'self'", '', $csp), 'kein Inline-Script erlaubt');
        }
    }

    public function testQueryStringIsIgnoredForRoutingAndCache(): void
    {
        $kernel = $this->kernel();
        $kernel->handle('GET', '/');

        $this->assertSame(200, $kernel->handle('GET', '/?utm_source=x')->status);
        $this->assertSame(1, $this->built);
    }

    public function testHeadFromCacheHasNoBody(): void
    {
        $kernel = $this->kernel();
        $kernel->handle('GET', '/');
        $res = $kernel->handle('HEAD', '/');

        $this->assertSame(200, $res->status);
        $this->assertSame('', $res->body);
    }

    public function testExceptionBecomes500WithoutLeakingDetails(): void
    {
        $kernel = $this->kernel(factory: fn() => throw new \RuntimeException('geheimes Passwort im Pfad /srv/x'));
        $prev = ini_set('error_log', '/dev/null');
        $res = $kernel->handle('GET', '/');
        ini_set('error_log', (string) $prev);

        $this->assertSame(500, $res->status);
        $this->assertStringNotContainsString('geheim', $res->body);
        $this->assertSame('nosniff', $res->headers['X-Content-Type-Options']);
    }

    private function adminKernel(?\Closure $adminFactory = null): Kernel
    {
        $adminFactory ??= function (): AdminController {
            $this->adminBuilt++;

            return new AdminController(new Context(
                new PostRepository($this->tmp . '/posts'),
                new PageRepository($this->tmp . '/static'),
                new Markdown('example.org'),
                new Media($this->tmp . '/uploads'),
                new Backup([]),
                new CustomCode($this->tmp . '/assets'),
                new Auth($this->tmp . '/auth.json', new LoginThrottle($this->tmp . '/throttle.json')),
                new PageCache($this->tmp . '/pages'),
                new Settings($this->tmp . '/settings.json', ['title' => 'Kopfsalat', 'tagline' => 'x', 'per_page' => 10]),
                Templates::engine(__DIR__ . '/../app/Views/admin', $this->tmp . '/admin-latte', autoRefresh: true),
                ['title' => 'Kopfsalat', 'tagline' => 'x', 'url' => 'https://example.org', 'lang' => 'de', 'per_page' => 10],
            ));
        };

        return new Kernel(new PageCache($this->tmp . '/pages'), fn() => throw new \LogicException('öffentliche App darf hier nicht gebaut werden'), true, $adminFactory);
    }

    private int $adminBuilt = 0;

    public function testAdminRequestsGetSecurityHeadersAndStayUncached(): void
    {
        $res = $this->adminKernel()->admin(new Request('GET', '/admin/login', [], '1.1.1.1', time(), new Session()));

        $this->assertSame(200, $res->status);
        $this->assertSame('no-store', $res->headers['Cache-Control']);
        $this->assertSame('nosniff', $res->headers['X-Content-Type-Options']);
        $this->assertStringContainsString("frame-ancestors 'none'", $res->headers['Content-Security-Policy']);
        $this->assertDirectoryDoesNotExist($this->tmp . '/pages');
    }

    public function testAdminIsOnlyBuiltForAdminRequests(): void
    {
        $kernel = $this->adminKernel();
        $this->assertSame(0, $this->adminBuilt);
        $kernel->admin(new Request('GET', '/admin/login', [], '1.1.1.1', time(), new Session()));

        $this->assertSame(1, $this->adminBuilt);
    }

    public function testAdminExceptionBecomes500WithoutDetails(): void
    {
        $kernel = $this->adminKernel(fn() => throw new \RuntimeException('geheim: /srv/pfad'));
        $prev = ini_set('error_log', '/dev/null');
        $res = $kernel->admin(new Request('GET', '/admin', [], '1.1.1.1', time(), new Session()));
        ini_set('error_log', (string) $prev);

        $this->assertSame(500, $res->status);
        $this->assertStringNotContainsString('geheim', $res->body);
        $this->assertSame('no-store', $res->headers['Cache-Control']);
    }

    public function testAdminIsNotAvailableWithoutAFactory(): void
    {
        $prev = ini_set('error_log', '/dev/null');
        $res = $this->kernel()->admin(new Request('GET', '/admin', [], '1.1.1.1', time(), new Session()));
        ini_set('error_log', (string) $prev);

        $this->assertSame(404, $res->status);
    }


    public function testSearchGetsItsQueryAndIsNeverCached(): void
    {
        $kernel = $this->kernel();

        $first = $kernel->handle('GET', '/suche?q=hallo');
        $second = $kernel->handle('GET', '/suche?q=nichts');

        $this->assertStringContainsString('1 Treffer', $first->body);
        $this->assertStringContainsString('Keine Treffer', $second->body);
        $this->assertSame(2, $this->built);
        $this->assertDirectoryDoesNotExist($this->tmp . '/pages');
    }


    public function testAdminGetsAFreshStyleNonceInHeaderAndPage(): void
    {
        $kernel = $this->adminKernel();
        $first = $kernel->admin(new Request('GET', '/admin/login', [], '1.1.1.1', time(), new Session()));
        $second = $kernel->admin(new Request('GET', '/admin/login', [], '1.1.1.1', time(), new Session()));

        preg_match("/style-src 'self' 'nonce-([A-Za-z0-9+\/=]{16,})'/", $first->headers['Content-Security-Policy'], $header);
        preg_match('#<meta name="csp-nonce" content="([^"]+)">#', $first->body, $meta);

        $this->assertNotEmpty($header[1] ?? '');
        $this->assertSame($header[1] ?? 'a', $meta[1] ?? 'b');
        $this->assertStringContainsString("default-src 'self'", $first->headers['Content-Security-Policy']);
        $this->assertStringContainsString("frame-ancestors 'none'", $first->headers['Content-Security-Policy']);
        $this->assertDoesNotMatchRegularExpression("/style-src 'self'[^;]*'unsafe-inline'/", $first->headers['Content-Security-Policy']);
        $this->assertNotSame($header[1] ?? '', preg_match("/nonce-([A-Za-z0-9+\/=]+)/", $second->headers['Content-Security-Policy'], $m2) ? $m2[1] : '');
    }

    public function testPublicPagesKeepTheStrictPolicyWithoutNonce(): void
    {
        $res = $this->kernel()->handle('GET', '/');

        $this->assertStringNotContainsString('nonce', $res->headers['Content-Security-Policy']);
    }

    public function testTrailingSlashRedirectsToTheCanonicalAddressKeepingTheQuery(): void
    {
        $kernel = $this->kernel();

        $res = $kernel->handle('GET', '/blog/a/');
        $this->assertSame(301, $res->status);
        $this->assertSame('/blog/a', $res->headers['Location']);
        $this->assertSame('/suche?q=x', $kernel->handle('GET', '/suche/?q=x')->headers['Location']);
        $this->assertSame(200, $kernel->handle('GET', '/')->status, 'die Startseite bleibt');
    }

    public function testTrailingSlashRedirectCannotLeaveTheSite(): void
    {
        foreach (['//evil.example//', '/a///', '//evil.example/a/', '/\\evil.example/', '/\\/evil.example/'] as $uri) {
            $location = $this->kernel()->handle('GET', $uri)->headers['Location'] ?? '/';
            $this->assertMatchesRegularExpression('#^/(?![/\\\\])#', $location, $uri);
        }
    }

    public function testErrorsAreReportedAndABrokenReportStillGivesThePlainErrorPage(): void
    {
        $seen = [];
        $kernel = fn(\Closure $report): Kernel => new Kernel(new PageCache($this->tmp . '/pages'), fn() => throw new \LogicException('kaputt'), false, null, $report);

        $this->assertSame(500, $kernel(function (\Throwable $e) use (&$seen): void {
            $seen[] = $e->getMessage();
        })->handle('GET', '/')->status);
        $this->assertSame(['kaputt'], $seen);
        $this->assertSame(500, $kernel(fn() => throw new \RuntimeException('Melden scheitert'))->handle('GET', '/')->status);
    }
}
