<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Controllers\Admin\Context;
use Blocc\Controllers\AdminController;
use Blocc\Core\Contrast;
use Blocc\Core\Csrf;
use Blocc\Core\Hooks;
use Blocc\Core\PageCache;
use Blocc\Core\Request;
use Blocc\Core\Response;
use Blocc\Core\Session;
use Blocc\Core\Totp;
use Blocc\Models\Auth;
use Blocc\Models\Backup;
use Blocc\Models\CustomCode;
use Blocc\Models\LoginThrottle;
use Blocc\Models\Media;
use Blocc\Models\Page;
use Blocc\Models\PageRepository;
use Blocc\Models\Post;
use Blocc\Models\PostRepository;
use Blocc\Models\Settings;
use Blocc\Views\Markdown;
use Blocc\Views\Templates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AdminTest extends TestCase
{
    use LinkAssertions;

    private const PASSWORD = 'ein-langes-passwort-123';
    private const NOW = 1_800_000_000; // 2027-01-15 08:00:00 UTC

    private string $tmp;
    private string $secret;
    private PostRepository $posts;
    private PageRepository $pages;
    private PageCache $cache;
    /** @var list<array{string, string, string, string}> [an, Betreff, Text, SMTP-Server] */
    private array $mails = [];
    /** @var list<\Closure> was erst nach der Antwort läuft */
    private array $later = [];
    private bool $mailWorks = true;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/blocc2-admin-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/posts', 0o777, true);
        $this->posts = new PostRepository($this->tmp . '/posts', new \DateTimeImmutable('@' . self::NOW));
        $this->pages = new PageRepository($this->tmp . '/static');
        $this->cache = new PageCache($this->tmp . '/pages', fn(): int => self::NOW);
        $this->auth()->setup('alex', 'alex@example.org', self::PASSWORD);
        $this->secret = Totp::generateSecret();
        $this->auth()->enableTotp(self::PASSWORD, $this->secret, Totp::code($this->secret, self::NOW - 300), '1.1.1.1', self::NOW - 300);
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

    private function auth(): Auth
    {
        $options = defined('PASSWORD_ARGON2ID') ? ['memory_cost' => 1024, 'time_cost' => 1, 'threads' => 1] : ['cost' => 4];

        return new Auth($this->tmp . '/auth.json', new LoginThrottle($this->tmp . '/throttle.json', 3, 600), $options);
    }

    /** @param array<string, array{state: string, note: string, time: int}> $modules */
    private function admin(bool $authRequired = true, ?\Closure $preview = null, ?\Blocc\Core\Hooks $hooks = null, bool $tools = true, array $modules = []): AdminController
    {
        return new AdminController(new Context(
            $this->posts,
            $this->pages,
            new Markdown('example.org'),
            new Media($this->tmp . '/uploads'),
            new Backup(['content/posts' => $this->tmp . '/posts']),
            new CustomCode($this->tmp . '/assets'),
            $this->auth(),
            $this->cache,
            new Settings($this->tmp . '/settings.json', ['title' => 'Kopfsalat', 'tagline' => 'x', 'per_page' => 10]),
            Templates::engine(__DIR__ . '/../app/Views/admin', $this->tmp . '/latte', autoRefresh: true),
            ['title' => 'Kopfsalat', 'tagline' => 'x', 'url' => 'https://example.org', 'lang' => 'de', 'per_page' => 10],
            $authRequired,
            $preview,
            $hooks ?? new Hooks(),
            function (string $to, string $subject, string $text, ?array $smtp = null): ?string {
                $this->mails[] = [$to, $subject, $text, $smtp['host'] ?? ''];

                return $this->mailWorks ? null : 'Anmeldung am Server gescheitert';
            },
            $tools ? new \Blocc\Models\Update($this->tmp, TestKey::public()) : null,
            $tools ? new \Blocc\Models\MailSettings($this->tmp . '/mail.json') : null,
            $modules,
            $tools ? $this->security() : null,
            function (\Closure $do): void {
                $this->later[] = $do;
            },
        ));
    }

    private function security(): \Blocc\Models\Security
    {
        return new \Blocc\Models\Security($this->tmp, TestKey::public());
    }

    /** Vorgemerkte Warnungen verschicken, wie es index.php nach der Antwort tut. @return list<string> Betreff und Text */
    private function alerts(): array
    {
        $out = [];
        $this->security()->deliver(function (string $subject, string $text) use (&$out): ?string {
            $out[] = "$subject\n$text";

            return null;
        }, self::NOW);

        return $out;
    }

    /** Code aus der zuletzt verschickten Mail eingeben. */
    private function confirmByMail(Session $session): Response
    {
        $this->assertSame(1, preg_match('/^[A-Z2-7]{4}-[A-Z2-7]{4}-[A-Z2-7]{4}$/m', $this->mails[array_key_last($this->mails)][2], $m));

        return $this->admin()->handle($this->req('POST', '/admin/confirm', ['csrf' => $this->csrf($session), 'code' => $m[0]], $session));
    }

    /** @param array<string, string> $post */
    private function req(string $method, string $path, array $post = [], ?Session $session = null, int $now = self::NOW, string $ip = '1.1.1.1', array $files = [], array $query = [], string $device = ''): Request
    {
        return new Request($method, $path, $post, $ip, $now, $session ?? new Session(), $query, $files, device: $device);
    }

    /** Legt ein PNG an und gibt es als Upload-Eintrag zurück. @return array{tmp_name: string, name: string} */
    private function upload(string $name = 'Urlaub.png', bool $valid = true): array
    {
        $file = $this->tmp . '/' . bin2hex(random_bytes(3)) . '.png';
        if ($valid) {
            imagepng(imagecreatetruecolor(800, 400), $file);
        } else {
            file_put_contents($file, 'kein bild');
        }

        return ['tmp_name' => $file, 'name' => $name];
    }

    private function loggedIn(int $seen = self::NOW): Session
    {
        $session = new Session(['admin' => true, 'since' => $seen, 'seen' => $seen, 'stamp' => $this->auth()->stamp()]);
        Csrf::token($session->data);

        return $session;
    }

    private function csrf(Session $s): string
    {
        return Csrf::token($s->data);
    }

    private function blogPost(string $slug, string $title = 'Titel', bool $draft = false, string $body = "Text\n", ?string $updated = null): void
    {
        $this->posts->save(new Post($slug, $title, new \DateTimeImmutable('2026-06-01 10:00'), $updated ? new \DateTimeImmutable($updated) : null, ['php'], 'Kurz', $draft, $body));
    }

    // ---------- Login ----------

    public function testRedirectsToLoginWhenNotLoggedIn(): void
    {
        $res = $this->admin()->handle($this->req('GET', '/admin'));

        $this->assertSame(302, $res->status);
        $this->assertSame('/admin/login', $res->headers['Location']);
    }

    public function testLoginFormHasCsrfTokenAndFields(): void
    {
        $session = new Session();
        $res = $this->admin()->handle($this->req('GET', '/admin/login', session: $session));

        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('<input type="hidden" name="csrf" value="' . $session->data['csrf'] . '">', $res->body);
        $this->assertMatchesRegularExpression('#<label for="user"[^>]*>Benutzername oder E-Mail</label>\s*<input[^>]*name="user"[^>]*autocomplete="username"[^>]*required#', $res->body);
        $this->assertStringContainsString('name="password"', $res->body);
        $this->assertStringContainsString('name="code"', $res->body);
        $this->assertSame(1, substr_count($res->body, '<h1'));
    }

    public function testLoginRejectsInvalidCsrfWithoutCountingAsFailedAttempt(): void
    {
        $session = new Session();
        $post = ['csrf' => 'falsch', 'user' => 'alex', 'password' => self::PASSWORD, 'code' => Totp::code($this->secret, self::NOW)];
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(403, $this->admin()->handle($this->req('POST', '/admin/login', $post, $session))->status);
        }
        $post['csrf'] = $this->csrf($session);

        $this->assertSame(302, $this->admin()->handle($this->req('POST', '/admin/login', $post, $session))->status);
    }

    public function testWrongCredentialsGive401WithAGenericMessageAndNoEcho(): void
    {
        $session = new Session();
        $res = $this->admin()->handle($this->req('POST', '/admin/login', ['csrf' => $this->csrf($session), 'user' => 'alex', 'password' => 'geheim-falsch-xyz', 'code' => '000000'], $session));

        $this->assertSame(401, $res->status);
        $this->assertStringContainsString('Login fehlgeschlagen', $res->body);
        $this->assertStringNotContainsString('geheim-falsch-xyz', $res->body);
        $this->assertArrayNotHasKey('admin', $session->data);
    }

    public function testPasswordAloneDoesNotLogIn(): void
    {
        $session = new Session();
        $post = ['csrf' => $this->csrf($session), 'password' => self::PASSWORD, 'code' => Totp::code($this->secret, self::NOW)];

        $this->assertSame(401, $this->admin()->handle($this->req('POST', '/admin/login', $post, $session))->status);
        $this->assertSame(302, $this->admin()->handle($this->req('POST', '/admin/login', $post + ['user' => 'alex@example.org'], $session))->status);
    }

    public function testUserNameAndEmailCanBeChangedWithThePassword(): void
    {
        $session = $this->loggedIn();
        $other = $this->loggedIn();
        $this->assertSame('/admin/login', $this->admin()->handle($this->req('GET', '/admin/identity'))->headers['Location']);
        $page = $this->admin()->handle($this->req('GET', '/admin/identity', session: $session))->body;
        $this->assertStringContainsString('value="alex"', $page);
        $this->assertStringContainsString('value="alex@example.org"', $page);
        $this->assertLink($this->admin()->handle($this->req('GET', '/admin/setup', session: $session))->body, '/admin/identity', 'Benutzername und E-Mail ändern');

        $post = ['csrf' => $this->csrf($session), 'user' => 'sam', 'email' => 'sam@example.org', 'password' => 'falsch-falsch-123'];
        $bad = $this->admin()->handle($this->req('POST', '/admin/identity', $post, $session));
        $this->assertSame(422, $bad->status);
        $this->assertStringContainsString('value="sam"', $bad->body, 'Eingabe bleibt stehen');
        $this->assertSame(403, $this->admin()->handle($this->req('POST', '/admin/identity', ['csrf' => 'x'] + $post, $session))->status);

        $ok = $this->admin()->handle($this->req('POST', '/admin/identity', ['password' => self::PASSWORD] + $post, $session));
        $this->assertSame('/admin/confirm', $ok->headers['Location'] ?? '');
        $this->assertSame('alex@example.org', $this->mails[0][0], 'Code geht an die bisherige Adresse, nicht an die neue');
        $this->assertSame('alex', $this->auth()->identity()['user']);
        $this->assertSame('/admin/identity?saved=1', $this->confirmByMail($session)->headers['Location'] ?? '');
        $this->assertSame(['user' => 'sam', 'email' => 'sam@example.org'], $this->auth()->identity());
        $this->assertSame(200, $this->admin()->handle($this->req('GET', '/admin', session: $session))->status, 'diese Sitzung bleibt');
        $this->assertSame(302, $this->admin()->handle($this->req('GET', '/admin', session: $other))->status, 'andere enden');
    }

    public function testSuccessfulLoginMarksSessionAndRequestsANewSessionId(): void
    {
        $session = new Session();
        $res = $this->admin()->handle($this->req('POST', '/admin/login', ['csrf' => $this->csrf($session), 'user' => 'alex', 'password' => self::PASSWORD, 'code' => Totp::code($this->secret, self::NOW)], $session));

        $this->assertSame(302, $res->status);
        $this->assertSame('/admin', $res->headers['Location']);
        $this->assertTrue($session->data['admin']);
        $this->assertTrue($session->regenerate, 'Session-Fixation: neue Session-ID nach Login');
    }

    public function testTooManyFailuresGive429(): void
    {
        $session = new Session();
        $post = ['csrf' => $this->csrf($session), 'user' => 'alex', 'password' => 'falsch-falsch-falsch', 'code' => '000000'];
        for ($i = 0; $i < 3; $i++) {
            $this->admin()->handle($this->req('POST', '/admin/login', $post, $session));
        }
        $post = ['csrf' => $this->csrf($session), 'user' => 'alex', 'password' => self::PASSWORD, 'code' => Totp::code($this->secret, self::NOW)];

        $this->assertSame(429, $this->admin()->handle($this->req('POST', '/admin/login', $post, $session))->status);
    }

    public function testStrangersBehindTheSameProxyCannotLockAKnownBrowserOut(): void
    {
        $login = function (string $password, int $now, string $device = ''): Session {
            $session = new Session();
            $this->admin()->handle($this->req('POST', '/admin/login', ['csrf' => $this->csrf($session), 'user' => 'alex', 'password' => $password, 'code' => Totp::code($this->secret, $now)], $session, $now, device: $device));

            return $session;
        };
        $device = (string) $login(self::PASSWORD, self::NOW)->device;
        $this->assertNotSame('', $device);
        for ($i = 0; $i < 3; $i++) {
            $this->assertNull($login('falsch-falsch-falsch', self::NOW + 30)->device);
        }

        $this->assertArrayNotHasKey('admin', $login(self::PASSWORD, self::NOW + 60)->data, 'unbekannter Browser: gesperrt');
        $known = $login(self::PASSWORD, self::NOW + 60, $device);
        $this->assertTrue($known->data['admin'] ?? false);

        $post = ['csrf' => $this->csrf($known), 'password' => self::PASSWORD];
        $this->assertStringNotContainsString('Zu viele Versuche', $this->admin()->handle($this->req('POST', '/admin/export', $post, $known, self::NOW + 90, device: $device))->body, 'auch im Dashboard');
    }

    public function testAResetPasswordMakesTheBrowserKnown(): void
    {
        $code = (string) $this->auth()->requestReset('alex', '1.1.1.1', self::NOW);
        $session = new Session();
        $this->admin()->handle($this->req('POST', '/admin/reset', ['csrf' => $this->csrf($session), 'code' => $code, 'new' => 'ein-neues-passwort-456', 'confirm' => 'ein-neues-passwort-456'], $session));
        $this->assertNotSame('1.1.1.1', $this->auth()->counter((string) $session->device, '1.1.1.1'));
    }

    public function testIdleSessionExpires(): void
    {
        $session = $this->loggedIn(seen: self::NOW - 1801);
        $res = $this->admin()->handle($this->req('GET', '/admin', session: $session));

        $this->assertSame('/admin/login', $res->headers['Location']);
        $this->assertArrayNotHasKey('admin', $session->data);
    }

    public function testLogoutNeedsCsrfAndDestroysTheSession(): void
    {
        $session = $this->loggedIn();
        $this->assertSame(403, $this->admin()->handle($this->req('POST', '/admin/logout', ['csrf' => 'x'], $session))->status);
        $this->assertTrue($session->data['admin']);

        $res = $this->admin()->handle($this->req('POST', '/admin/logout', ['csrf' => $this->csrf($session)], $session));

        $this->assertSame('/admin/login', $res->headers['Location']);
        $this->assertTrue($session->destroy);
    }

    public function testWithoutAuthTheAdminIsOpenAndLoginRedirectsToTheList(): void
    {
        $this->assertSame(200, $this->admin(authRequired: false)->handle($this->req('GET', '/admin'))->status);
        $res = $this->admin(authRequired: false)->handle($this->req('GET', '/admin/login'));
        $this->assertSame('/admin', $res->headers['Location']);
    }

    public function testWithoutAuthSavingStillNeedsCsrf(): void
    {
        $session = new Session();
        $admin = $this->admin(authRequired: false);
        $admin->handle($this->req('GET', '/admin/new', session: $session));
        $res = $admin->handle($this->req('POST', '/admin/save', $this->form($session, ['csrf' => 'falsch']), $session));

        $this->assertSame(403, $res->status);
    }

    // ---------- Liste und Formular ----------

    public function testListShowsDraftsLinksAndEscapesTitles(): void
    {
        $this->blogPost('a', 'Normal');
        $this->blogPost('b', '<script>alert(1)</script>', draft: true);
        $body = $this->admin()->handle($this->req('GET', '/admin', session: $this->loggedIn()))->body;

        $this->assertLink($body, '/admin/edit/a', 'Normal');
        $this->assertStringContainsString('Entwurf', $body);
        $this->assertStringContainsString('&lt;script&gt;', $body);
        $this->assertStringNotContainsString('<script>alert', $body);
        $this->assertStringContainsString('<a href="/admin/new"', $body);
        $this->assertStringContainsString('action="/admin/logout"', $body);
    }

    public function testNewFormIsEmptyWithCurrentDate(): void
    {
        $body = $this->admin()->handle($this->req('GET', '/admin/new', session: $this->loggedIn()))->body;

        $this->assertStringContainsString('<form method="post" action="/admin/save"', $body);
        $this->assertStringContainsString('name="date" value="2027-01-15T08:00"', $body);
        $this->assertStringContainsString('<textarea', $body);
        $this->assertSame(1, substr_count($body, '<h1'));
    }

    public function testEditFormIsPrefilledAndEscaped(): void
    {
        $this->blogPost('a', 'Mit "Quotes" & <b>', body: "Zeile & <i>\n");
        $body = $this->admin()->handle($this->req('GET', '/admin/edit/a', session: $this->loggedIn()))->body;

        $this->assertStringContainsString('value="Mit &quot;Quotes&quot; &amp; &lt;b&gt;"', $body);
        $this->assertStringContainsString('Zeile &amp; &lt;i&gt;', $body);
        $this->assertStringContainsString('name="date" value="2026-06-01T10:00"', $body);
        $this->assertStringContainsString('name="edit" value="1"', $body);
    }

    public function testEditOfUnknownPostIs404(): void
    {
        $this->assertSame(404, $this->admin()->handle($this->req('GET', '/admin/edit/gibt-es-nicht', session: $this->loggedIn()))->status);
        $this->assertSame(404, $this->admin()->handle($this->req('GET', '/admin/unbekannt', session: $this->loggedIn()))->status);
    }

    public function testWrongMethodIs405(): void
    {
        $this->assertSame(405, $this->admin()->handle($this->req('GET', '/admin/save', session: $this->loggedIn()))->status);
    }

    // ---------- Speichern ----------

    /** @return array<string, string> */
    private function form(Session $s, array $over = []): array
    {
        return $over + ['csrf' => $this->csrf($s), 'title' => 'Mein Beitrag', 'slug' => '', 'date' => '2027-01-15T08:00', 'tags' => 'PHP, Blog ,, php', 'summary' => 'Kurz', 'body' => "Hallo\r\nWelt"];
    }

    public function testSaveCreatesPostWithSlugFromTitleAndClearsThePageCache(): void
    {
        $this->cache->write('/', 'alt');
        $session = $this->loggedIn();
        $res = $this->admin()->handle($this->req('POST', '/admin/save', $this->form($session, ['title' => 'Über Größe']), $session));

        $this->assertSame(302, $res->status);
        $this->assertSame('/admin/edit/ueber-groesse?saved=1', $res->headers['Location']);
        $saved = $this->posts->get('ueber-groesse');
        $this->assertNotNull($saved);
        $this->assertSame(['PHP', 'Blog'], $saved->tags, 'Kommagetrennt, getrimmt, ohne Leere und Duplikate');
        $this->assertSame("Hallo\nWelt", $saved->body, 'CRLF wird zu LF');
        $this->assertFalse($saved->draft);
        $this->assertNull($this->cache->read('/'), 'Seiten-Cache muss geleert sein');
    }

    public function testSaveChecksCsrfBeforeAnything(): void
    {
        $session = $this->loggedIn();
        $res = $this->admin()->handle($this->req('POST', '/admin/save', $this->form($session, ['csrf' => 'falsch']), $session));

        $this->assertSame(403, $res->status);
        $this->assertSame([], $this->posts->every());
    }

    public function testSaveRequiresALoggedInSession(): void
    {
        $session = new Session();
        $res = $this->admin()->handle($this->req('POST', '/admin/save', $this->form($session), $session));

        $this->assertSame('/admin/login?expired=1', $res->headers['Location']);
        $this->assertSame([], $this->posts->every());
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function invalidForms(): iterable
    {
        yield 'empty title' => [['title' => ' '], 'Titel fehlt'];
        yield 'bad date' => [['date' => 'gestern'], 'Datum ungültig'];
        yield 'unusable slug' => [['title' => '!!!'], 'URL-Slug'];
        yield 'bad explicit slug' => [['slug' => '../x'], 'URL-Slug'];
    }

    /** @param array<string, string> $override */
    #[DataProvider('invalidForms')]
    public function testInvalidInputGives422KeepsValuesAndSavesNothing(array $override, string $message): void
    {
        $session = $this->loggedIn();
        $res = $this->admin()->handle($this->req('POST', '/admin/save', $this->form($session, $override + ['summary' => 'Bleibt "erhalten"']), $session));

        $this->assertSame(422, $res->status);
        $this->assertStringContainsString($message, $res->body);
        $this->assertStringContainsString('role="alert"', $res->body);
        $this->assertStringContainsString('Bleibt &quot;erhalten&quot;', $res->body);
        $this->assertSame([], $this->posts->every());
    }

    public function testCreatingWithAnExistingSlugIsRejected(): void
    {
        $this->blogPost('mein-beitrag', 'Original');
        $session = $this->loggedIn();
        $res = $this->admin()->handle($this->req('POST', '/admin/save', $this->form($session), $session));

        $this->assertSame(422, $res->status);
        $this->assertSame('Original', $this->posts->get('mein-beitrag')?->title);
    }

    public function testEditingChangedContentSetsUpdatedOtherwiseKeepsIt(): void
    {
        $this->blogPost('a', 'Titel', body: "alt\n");
        $session = $this->loggedIn();
        $same = $this->form($session, ['edit' => '1', 'slug' => 'a', 'title' => 'Titel', 'date' => '2026-06-01T10:00', 'tags' => 'php', 'summary' => 'Kurz', 'body' => 'alt']);
        $this->admin()->handle($this->req('POST', '/admin/save', $same, $session));
        $this->assertNull($this->posts->get('a')?->updated, 'unverändert: kein updated');

        $this->admin()->handle($this->req('POST', '/admin/save', ['body' => 'neu'] + $same, $session));
        $this->assertSame('2027-01-15 08:00', $this->posts->get('a')?->updated?->format('Y-m-d H:i'));
    }

    public function testEditOfUnknownPostCannotCreateOne(): void
    {
        $session = $this->loggedIn();
        $res = $this->admin()->handle($this->req('POST', '/admin/save', $this->form($session, ['edit' => '1', 'slug' => 'gibt-es-nicht']), $session));

        $this->assertSame(404, $res->status);
        $this->assertSame([], $this->posts->every());
    }

    public function testDraftCheckboxSavesDraft(): void
    {
        $session = $this->loggedIn();
        $this->admin()->handle($this->req('POST', '/admin/save', $this->form($session, ['draft' => '1']), $session));

        $this->assertTrue($this->posts->get('mein-beitrag')?->draft);
    }

    // ---------- Einstellungen ----------

    /**
     * @param array<string, string> $override
     * @return array<string, string>
     */
    private function settingsForm(Session $s, array $override = []): array
    {
        return $override + [
            'csrf' => $this->csrf($s), 'password' => self::PASSWORD, 'title' => 'Neuer Titel', 'tagline' => 'Neue Zeile', 'per_page' => '7', 'theme' => 'dark',
            'accent' => '#9d174d', 'accent_dark' => '#f9a8d4', 'footer_text' => 'Fußtext', 'contact_email' => 'kontakt@example.org',
            'toc_min' => '3', 'related_count' => '3', 'reading_time' => '1', 'sidebar' => 'right', 'reading_width' => '70', 'font_size' => '18', 'body_font' => 'serif', 'show_search' => '1',
        ];
    }

    public function testSettingsNeedLogin(): void
    {
        $this->assertSame('/admin/login', $this->admin()->handle($this->req('GET', '/admin/settings'))->headers['Location']);
        $this->assertSame('/admin/login?expired=1', $this->admin()->handle($this->req('POST', '/admin/settings'))->headers['Location']);
    }

    public function testSettingsFormShowsTheCurrentValues(): void
    {
        $session = $this->loggedIn();
        $res = $this->admin()->handle($this->req('GET', '/admin/settings', session: $session));

        $this->assertSame(200, $res->status);
        $this->assertSame(1, substr_count($res->body, '<h1'));
        $this->assertStringContainsString('<input type="hidden" name="csrf" value="' . $session->data['csrf'] . '">', $res->body);
        $this->assertMatchesRegularExpression('/name="title"[^>]*value="Kopfsalat"/', $res->body);
        $this->assertMatchesRegularExpression('/name="per_page"[^>]*value="10"/', $res->body);
        $this->assertMatchesRegularExpression('/name="accent"[^>]*value="#93501a"/', $res->body);
        $this->assertMatchesRegularExpression('/<option value="system"[^>]*selected/', $res->body);
        $this->assertStringContainsString('Kontrast', $res->body);
    }

    public function testSettingsAreLinkedInTheAdminNavigation(): void
    {
        $res = $this->admin()->handle($this->req('GET', '/admin', session: $this->loggedIn()));

        $this->assertLink($res->body, '/admin/settings', 'Einstellungen');
    }

    public function testSavingSettingsStoresThemClearsTheCacheAndRedirects(): void
    {
        $session = $this->loggedIn();
        $this->cache->write('/', 'alt');
        $res = $this->admin()->handle($this->req('POST', '/admin/settings', $this->settingsForm($session), $session));

        $this->assertSame(302, $res->status);
        $this->assertSame('/admin/settings?saved=1', $res->headers['Location']);
        $this->assertNull($this->cache->read('/'), 'Seiten-Cache muss geleert sein');
        $stored = new Settings($this->tmp . '/settings.json', ['title' => 'x', 'tagline' => 'x', 'per_page' => 10])->all();
        $this->assertSame('Neuer Titel', $stored['title']);
        $this->assertSame(7, $stored['per_page']);
        $this->assertSame('dark', $stored['theme']);
        $this->assertSame('#9d174d', $stored['accent']);
    }

    public function testSavedNoticeIsAnnounced(): void
    {
        $res = $this->admin()->handle(new Request('GET', '/admin/settings', [], '1.1.1.1', self::NOW, $this->loggedIn(), ['saved' => '1']));

        $this->assertStringContainsString('role="status"', $res->body);
    }

    public function testInvalidSettingsGive422WithFieldErrorsKeepInputAndSaveNothing(): void
    {
        $session = $this->loggedIn();
        $res = $this->admin()->handle($this->req('POST', '/admin/settings', $this->settingsForm($session, ['title' => '', 'accent' => '#ffee00', 'footer_text' => 'bleibt stehen']), $session));

        $this->assertSame(422, $res->status);
        $this->assertStringContainsString('Titel fehlt.', $res->body);
        $this->assertStringContainsString('Kontrast zu gering', $res->body);
        $this->assertStringContainsString('role="alert"', $res->body);
        $this->assertStringContainsString('bleibt stehen', $res->body, 'Eingabe der übrigen Felder bleibt erhalten');
        $this->assertFileDoesNotExist($this->tmp . '/settings.json');
    }

    public function testSettingsRejectAMissingCsrfToken(): void
    {
        $session = $this->loggedIn();
        $res = $this->admin()->handle($this->req('POST', '/admin/settings', $this->settingsForm($session, ['csrf' => 'falsch']), $session));

        $this->assertSame(403, $res->status);
        $this->assertFileDoesNotExist($this->tmp . '/settings.json');
    }

    public function testSettingsFormHintsTheContrastOfTheStoredAccent(): void
    {
        $res = $this->admin()->handle($this->req('GET', '/admin/settings', session: $this->loggedIn()));
        $expected = number_format(Contrast::ratio('#93501a', \Blocc\Models\Settings::LIGHT_BACKGROUND), 1, ',', '');

        $this->assertStringContainsString("$expected:1", $res->body);
    }

    // ---------- Alle Antworten ----------

    public function testEveryResponseIsNotCachedAndNotIndexed(): void
    {
        $responses = [
            $this->admin()->handle($this->req('GET', '/admin')),
            $this->admin()->handle($this->req('GET', '/admin/login')),
            $this->admin()->handle($this->req('GET', '/admin', session: $this->loggedIn())),
            $this->admin()->handle($this->req('GET', '/admin/nix', session: $this->loggedIn())),
        ];

        foreach ($responses as $res) {
            $this->assertInstanceOf(Response::class, $res);
            $this->assertSame('no-store', $res->headers['Cache-Control']);
            $this->assertSame('noindex, nofollow', $res->headers['X-Robots-Tag']);
        }
    }


    // ---------- Kategorie im Formular ----------

    public function testPostFormOffersExistingCategoriesAndStoresTheChosenOne(): void
    {
        $this->posts->save(new Post('alt', 'Alt', new \DateTimeImmutable('2026-06-01 10:00'), null, [], '', false, "Text\n", 'Reisen'));
        $session = $this->loggedIn();

        $form = $this->admin()->handle($this->req('GET', '/admin/new', session: $session))->body;
        $this->assertMatchesRegularExpression('#<input[^>]*name="category"[^>]*list="categories"#', $form);
        $this->assertStringContainsString('<datalist id="categories"><option value="Reisen"></datalist>', preg_replace('/\s*\R\s*/', '', $form));

        $post = ['csrf' => $this->csrf($session), 'title' => 'Neu', 'slug' => 'neu', 'date' => '2026-06-02T10:00', 'category' => ' Küche ', 'body' => 'Text'];
        $this->admin()->handle($this->req('POST', '/admin/save', $post, $session));

        $this->assertSame('Küche', $this->posts->get('neu')?->category);
    }


    // ---------- Statische Seiten ----------

    public function testPagesListNeedsLoginAndShowsExistingPages(): void
    {
        $this->assertSame(302, $this->admin()->handle($this->req('GET', '/admin/pages'))->status);

        $this->pages->save(new Page('impressum', 'Impressum', 'Text', false, true, 0));
        $res = $this->admin()->handle($this->req('GET', '/admin/pages', session: $this->loggedIn()));

        $this->assertSame(200, $res->status);
        $this->assertLink($res->body, '/admin/pages/edit/impressum', 'Impressum');
        $this->assertLink($res->body, '/admin/pages/new', 'Neue Seite');
    }

    public function testNavigationLinksToPages(): void
    {
        $res = $this->admin()->handle($this->req('GET', '/admin', session: $this->loggedIn()));

        $this->assertLink($res->body, '/admin/pages', 'Seiten');
    }

    public function testCreatingAPageStoresItAndClearsTheCache(): void
    {
        $this->cache->write('/x', 'alt');
        $session = $this->loggedIn();
        $post = ['csrf' => $this->csrf($session), 'title' => 'Über mich', 'slug' => '', 'order' => '2', 'nav' => '1', 'body' => 'Hallo'];

        $res = $this->admin()->handle($this->req('POST', '/admin/pages/save', $post, $session));

        $this->assertSame(302, $res->status);
        $this->assertSame('/admin/pages/edit/ueber-mich?saved=1', $res->headers['Location']);
        $page = $this->pages->find('ueber-mich');
        $this->assertSame('Über mich', $page?->title);
        $this->assertTrue($page?->nav);
        $this->assertFalse($page?->footer);
        $this->assertSame(2, $page?->order);
        $this->assertNull($this->cache->read('/x'));
    }

    public function testPageFormRejectsReservedDuplicateAndEmptyValues(): void
    {
        $this->pages->save(new Page('da', 'Da', '', false, false, 0));
        $session = $this->loggedIn();
        $base = ['csrf' => $this->csrf($session), 'body' => 'x', 'order' => '0'];

        foreach ([['title' => 'Archiv', 'slug' => 'archiv'], ['title' => 'Da', 'slug' => 'da'], ['title' => '', 'slug' => 'leer']] as $bad) {
            $res = $this->admin()->handle($this->req('POST', '/admin/pages/save', $bad + $base, $session));
            $this->assertSame(422, $res->status, $bad['slug']);
            $this->assertStringContainsString('role="alert"', $res->body);
        }
        $this->assertFalse($this->pages->exists('archiv'));
    }

    public function testEditingAPageKeepsTheSlugAndRejectsBadCsrf(): void
    {
        $this->pages->save(new Page('impressum', 'Impressum', 'alt', false, false, 0));
        $session = $this->loggedIn();

        $form = $this->admin()->handle($this->req('GET', '/admin/pages/edit/impressum', session: $session));
        $this->assertStringContainsString('value="Impressum"', $form->body);
        $this->assertSame(404, $this->admin()->handle($this->req('GET', '/admin/pages/edit/nope', session: $session))->status);

        $post = ['csrf' => 'falsch', 'edit' => '1', 'slug' => 'impressum', 'title' => 'Neu', 'body' => 'neu', 'order' => '0'];
        $this->assertSame(403, $this->admin()->handle($this->req('POST', '/admin/pages/save', $post, $session))->status);

        $post['csrf'] = $this->csrf($session);
        $this->admin()->handle($this->req('POST', '/admin/pages/save', $post, $session));
        $this->assertSame('Neu', $this->pages->find('impressum')?->title);
    }


    // ---------- Medien und Titelbild ----------

    public function testMediaPageNeedsLoginAndOffersAnUploadForm(): void
    {
        $this->assertSame(302, $this->admin()->handle($this->req('GET', '/admin/media'))->status);

        $res = $this->admin()->handle($this->req('GET', '/admin/media', session: $this->loggedIn()));

        $this->assertSame(200, $res->status);
        $this->assertMatchesRegularExpression('#<form[^>]*action="/admin/media/upload"[^>]*enctype="multipart/form-data"#', $res->body);
        $this->assertStringContainsString('name="file"', $res->body);
        $this->assertLink($res->body, '/admin/media', 'Medien');
    }

    public function testUploadStoresTheImageAndTheLibraryShowsItWithAMarkdownSnippet(): void
    {
        $session = $this->loggedIn();
        $res = $this->admin()->handle($this->req('POST', '/admin/media/upload', ['csrf' => $this->csrf($session)], $session, files: ['file' => $this->upload()]));

        $this->assertSame(302, $res->status);
        $this->assertSame('/admin/media?saved=1', $res->headers['Location']);
        $all = new Media($this->tmp . '/uploads')->all();
        $this->assertCount(1, $all);

        $page = $this->admin()->handle($this->req('GET', '/admin/media', session: $session))->body;
        $this->assertStringContainsString('![](/uploads/' . $all[0]['name'] . '-800.webp)', $page);
        $this->assertStringContainsString('<img src="/uploads/' . $all[0]['name'] . '-800.webp"', $page);
    }

    public function testUploadRejectsBadFilesMissingFilesAndBadCsrf(): void
    {
        $session = $this->loggedIn();
        $ok = ['csrf' => $this->csrf($session)];

        $bad = $this->admin()->handle($this->req('POST', '/admin/media/upload', $ok, $session, files: ['file' => $this->upload('x.png', false)]));
        $this->assertSame(422, $bad->status);
        $this->assertStringContainsString('kein unterstütztes Bild', $bad->body);

        $none = $this->admin()->handle($this->req('POST', '/admin/media/upload', $ok, $session));
        $this->assertSame(422, $none->status);
        $this->assertStringContainsString('Bitte eine Bilddatei auswählen', $none->body);

        $this->assertSame(403, $this->admin()->handle($this->req('POST', '/admin/media/upload', ['csrf' => 'x'], $session, files: ['file' => $this->upload()]))->status);
        $this->assertSame([], new Media($this->tmp . '/uploads')->all());
    }

    public function testPostFormHasCoverFieldsAndMultipartEncoding(): void
    {
        $name = new Media($this->tmp . '/uploads')->store($this->upload()['tmp_name'], 'a.png');
        $form = $this->admin()->handle($this->req('GET', '/admin/new', session: $this->loggedIn()))->body;

        $this->assertMatchesRegularExpression('#<form[^>]*action="/admin/save"[^>]*enctype="multipart/form-data"#', $form);
        $this->assertStringContainsString('name="image_file"', $form);
        $this->assertStringContainsString('name="image_alt"', $form);
        $this->assertStringContainsString('<option value="' . $name . '"', $form);
    }

    public function testSavingWithAnExistingImageNeedsAltText(): void
    {
        $name = new Media($this->tmp . '/uploads')->store($this->upload()['tmp_name'], 'a.png');
        $session = $this->loggedIn();
        $base = ['csrf' => $this->csrf($session), 'title' => 'Mit Bild', 'slug' => 'mit-bild', 'date' => '2026-06-02T10:00', 'body' => 'x', 'image' => $name];

        $res = $this->admin()->handle($this->req('POST', '/admin/save', $base, $session));
        $this->assertSame(422, $res->status);
        $this->assertStringContainsString('Alt-Text', $res->body);
        $this->assertNull($this->posts->get('mit-bild'));

        $this->admin()->handle($this->req('POST', '/admin/save', $base + ['image_alt' => 'Ein Urlaubsfoto'], $session));
        $post = $this->posts->get('mit-bild');
        $this->assertSame($name, $post?->image);
        $this->assertSame('Ein Urlaubsfoto', $post?->imageAlt);
    }

    public function testSavingWithAnUploadedCoverStoresItAndRejectsBadOnes(): void
    {
        $session = $this->loggedIn();
        $post = ['csrf' => $this->csrf($session), 'title' => 'Hochgeladen', 'slug' => 'hoch', 'date' => '2026-06-02T10:00', 'body' => 'x', 'image_alt' => 'Mein Bild'];

        $this->admin()->handle($this->req('POST', '/admin/save', $post, $session, files: ['image_file' => $this->upload('Mein Strand.png')]));
        $this->assertMatchesRegularExpression('/^mein-strand-[0-9a-f]{8}$/', $this->posts->get('hoch')?->image ?? '');

        $bad = $this->admin()->handle($this->req('POST', '/admin/save', ['slug' => 'schlecht'] + $post, $session, files: ['image_file' => $this->upload('x.png', false)]));
        $this->assertSame(422, $bad->status);
        $this->assertNull($this->posts->get('schlecht'));
    }

    public function testSavingWithoutImageClearsAltAndKeepsPostValid(): void
    {
        $session = $this->loggedIn();
        $post = ['csrf' => $this->csrf($session), 'title' => 'Ohne', 'slug' => 'ohne', 'date' => '2026-06-02T10:00', 'body' => 'x', 'image_alt' => 'Verwaist'];

        $this->admin()->handle($this->req('POST', '/admin/save', $post, $session));

        $this->assertSame('', $this->posts->get('ohne')?->image);
        $this->assertSame('', $this->posts->get('ohne')?->imageAlt);
    }


    private const PROFILE = ['author', 'bio', 'website', 'github', 'linkedin', 'x', 'youtube', 'instagram', 'discord'];

    public function testProfileHasItsOwnPageAndIsNotPartOfTheSettings(): void
    {
        $session = $this->loggedIn();

        $profile = $this->admin()->handle($this->req('GET', '/admin/profile', session: $session))->body;
        $settings = $this->admin()->handle($this->req('GET', '/admin/settings', session: $session))->body;

        foreach (self::PROFILE as $field) {
            $this->assertStringContainsString('name="' . $field . '"', $profile, $field);
            $this->assertStringNotContainsString('name="' . $field . '"', $settings, "$field gehört nicht mehr zu den Einstellungen");
        }
        $this->assertStringNotContainsString('name="accent"', $profile);
        $this->assertLink($settings, '/admin/profile', 'Profil');
    }

    public function testSavingTheProfileKeepsTheOtherSettings(): void
    {
        $session = $this->loggedIn();
        $store = fn(): Settings => new Settings($this->tmp . '/settings.json', ['title' => 'x', 'tagline' => 'x', 'per_page' => 10]);
        $store()->save(['title' => 'Mein Blog', 'tagline' => 'Notizen', 'per_page' => '7', 'theme' => 'dark', 'accent' => '#075985', 'accent_dark' => '#d4a278',
            'toc_min' => '3', 'related_count' => '3', 'reading_time' => '1', 'sidebar' => 'right', 'reading_width' => '70', 'font_size' => '18', 'body_font' => 'serif', 'show_search' => '1']);

        $res = $this->admin()->handle($this->req('POST', '/admin/profile', ['csrf' => $this->csrf($session), 'author' => 'Alex', 'bio' => 'Hallo', 'github' => 'https://github.com/alex'], $session));

        $this->assertSame(302, $res->status);
        $this->assertSame('/admin/profile?saved=1', $res->headers['Location']);
        $all = $store()->all();
        $this->assertSame('Alex', $all['author']);
        $this->assertSame('https://github.com/alex', $all['github']);
        $this->assertSame('Mein Blog', $all['title']);
        $this->assertSame(7, $all['per_page']);
        $this->assertSame('dark', $all['theme']);
    }

    public function testSavingTheSettingsKeepsTheProfile(): void
    {
        $session = $this->loggedIn();
        $store = fn(): Settings => new Settings($this->tmp . '/settings.json', ['title' => 'x', 'tagline' => 'x', 'per_page' => 10]);
        $this->admin()->handle($this->req('POST', '/admin/profile', ['csrf' => $this->csrf($session), 'author' => 'Alex'], $session));

        $post = ['csrf' => $this->csrf($session), 'password' => self::PASSWORD, 'title' => 'Neu', 'tagline' => '', 'per_page' => '10', 'theme' => 'system', 'accent' => '#93501a', 'accent_dark' => '#d4a278',
            'footer_text' => '', 'contact_email' => '', 'toc_min' => '3', 'related_count' => '3', 'reading_time' => '1', 'sidebar' => 'right', 'reading_width' => '70', 'font_size' => '18', 'body_font' => 'serif', 'show_search' => '1'];
        $this->assertSame(302, $this->admin()->handle($this->req('POST', '/admin/settings', $post, $session))->status);

        $this->assertSame('Alex', $store()->all()['author']);
        $this->assertSame('Neu', $store()->all()['title']);
    }

    public function testInvalidProfileLinkIsRejectedAndShownInTheForm(): void
    {
        $session = $this->loggedIn();

        $res = $this->admin()->handle($this->req('POST', '/admin/profile', ['csrf' => $this->csrf($session), 'author' => 'Alex', 'github' => 'javascript:alert(1)'], $session));

        $this->assertSame(422, $res->status);
        $this->assertStringContainsString('https://', $res->body);
        $this->assertStringContainsString('value="Alex"', $res->body);
        $this->assertSame(403, $this->admin()->handle($this->req('POST', '/admin/profile', ['author' => 'x'], $session))->status, 'ohne CSRF-Token');
    }



    public function testSavingAScheduledPostMarksWhenTheCacheMustExpire(): void
    {
        $session = $this->loggedIn();
        $post = ['csrf' => $this->csrf($session), 'title' => 'Später', 'slug' => 'spaeter', 'date' => '2027-02-01T10:00', 'body' => 'x'];

        $this->admin()->handle($this->req('POST', '/admin/save', $post, $session));

        $this->assertSame((string) new \DateTimeImmutable('2027-02-01 10:00')->getTimestamp(), trim((string) file_get_contents($this->tmp . '/pages/expires.txt')));
    }


    // ---------- Übersicht und Systemstatus ----------

    public function testStatusTabsCountPostsAndMarkTheCurrentOne(): void
    {
        $this->blogPost('a');
        $this->blogPost('b');
        $this->blogPost('c', draft: true);
        $this->posts->save(new Post('d', 'Später', new \DateTimeImmutable('2030-01-01 10:00'), null, [], '', false, 'x'));
        $body = $this->admin()->handle($this->req('GET', '/admin', session: $this->loggedIn(), query: ['status' => 'draft', 'q' => 'c', 'sort' => 'title']))->body;
        $tab = fn(string $label, int $count): string => '#<a href="([^"]*)"([^>]*)>' . $label . '<span[^>]*>' . $count . '</span></a>#';

        foreach (['Alle' => 4, 'Veröffentlicht' => 2, 'Entwürfe' => 1, 'Geplant' => 1] as $label => $count) {
            $this->assertMatchesRegularExpression($tab($label, $count), $body, $label);
        }
        preg_match($tab('Entwürfe', 1), $body, $draft);
        preg_match($tab('Geplant', 1), $body, $planned);
        $this->assertStringContainsString('aria-current="true"', $draft[2]);
        $this->assertStringNotContainsString('aria-current', $planned[2]);
        $this->assertSame('/admin?status=scheduled&amp;q=c&amp;sort=title', $planned[1], 'Suche und Sortierung bleiben beim Wechsel');
        $this->assertMatchesRegularExpression('#<input type="hidden" name="status" value="draft">#', $body, 'der Status bleibt beim Suchen');
    }

    public function testBrokenFilesAreReportedOnTheListPage(): void
    {
        mkdir($this->tmp . '/posts/kaputt');
        file_put_contents($this->tmp . '/posts/kaputt/post.md', 'kein frontmatter');

        $res = $this->admin()->handle($this->req('GET', '/admin', session: $this->loggedIn()));

        $this->assertMatchesRegularExpression('#role="alert".*kaputt: Frontmatter fehlt#s', $res->body);
    }

    public function testThereIsNoSystemPageAnymore(): void
    {
        $session = $this->loggedIn();

        $this->assertSame(404, $this->admin()->handle($this->req('GET', '/admin/system', session: $session))->status);
        $this->assertStringNotContainsString('/admin/system', $this->admin()->handle($this->req('GET', '/admin', session: $session))->body);
    }


    // ---------- Sicherung ----------

    public function testExportDownloadsAZipOnlyForPostWithValidCsrf(): void
    {
        $this->blogPost('a');
        $session = $this->loggedIn();

        $page = $this->admin()->handle($this->req('GET', '/admin/export', session: $session));
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('name="password"', $page->body);
        $this->assertStringContainsString('name="code"', $page->body);
        $this->assertSame(403, $this->admin()->handle($this->req('POST', '/admin/export', ['csrf' => 'x'], $session))->status);

        $csrf = $this->csrf($session);
        $code = Totp::code($this->secret, self::NOW);
        foreach ([[], ['password' => 'falsch', 'code' => $code], ['password' => self::PASSWORD], ['password' => self::PASSWORD, 'code' => '000000']] as $i => $input) {
            $res = $this->admin()->handle($this->req('POST', '/admin/export', ['csrf' => $csrf] + $input, $session, ip: "9.9.9.$i"));
            $this->assertSame([422, null], [$res->status, $res->file], 'eine offene Sitzung allein reicht nicht');
        }
        $this->assertSame([], $this->alerts());

        $res = $this->admin()->handle($this->req('POST', '/admin/export', ['csrf' => $csrf, 'password' => self::PASSWORD, 'code' => $code], $session));
        $this->assertSame(200, $res->status);
        $this->assertSame('application/zip', $res->headers['Content-Type']);
        $this->assertMatchesRegularExpression('/^attachment; filename="blog-backup-\d{8}\.zip"$/', $res->headers['Content-Disposition']);
        $zip = (string) file_get_contents((string) $res->file);
        unlink((string) $res->file);
        $this->assertStringStartsWith('PK', $zip);
        $this->assertStringContainsString('a/post.md', $zip);
        $this->assertStringContainsString('Backup', implode($this->alerts()));
        $this->assertSame('backup', $this->security()->events()[0]['kind']);
    }

    public function testLoginsAreLoggedWithoutWhatWasTyped(): void
    {
        $this->admin()->handle($this->req('POST', '/admin/login', ['csrf' => $this->csrf($s = new Session()), 'user' => 'mein-passwort-im-falschen-feld', 'password' => 'x'], $s));
        $this->admin()->handle($this->req('POST', '/admin/login', ['csrf' => $this->csrf($s = new Session()), 'user' => 'alex', 'password' => self::PASSWORD, 'code' => Totp::code($this->secret, self::NOW)], $s));

        $this->assertSame(['login', 'login-failed'], array_column($this->security()->events(), 'kind'));
        $this->assertStringNotContainsString('mein-passwort', (string) json_encode($this->security()->events()));
    }

    public function testTheDecoyLoginNeverOpensAnythingAndRaisesAnAlarm(): void
    {
        $this->security()->protect();
        preg_match('/^Passwort: (\S+)$/m', (string) file_get_contents($this->tmp . '/storage/zugangsdaten.txt'), $m);
        $res = $this->admin()->handle($this->req('POST', '/admin/login', ['csrf' => $this->csrf($s = new Session()), 'user' => 'redaktion', 'password' => $m[1]], $s));

        $this->assertSame(401, $res->status);
        $this->assertArrayNotHasKey('admin', $s->data);
        $this->assertStringContainsString('ALARM', implode($this->alerts()));
    }

    public function testTheSecurityPageShowsWhatHappenedAndEscapesIt(): void
    {
        $this->security()->log('probe', '/<b>x</b>.env', '203.0.113.9', self::NOW);
        $this->security()->report('php', 'TypeError', '<script>alert(1)</script>', '/app/A.php', 3, 'GET /', self::NOW);
        $page = $this->admin()->handle($this->req('GET', '/admin/security', session: $session = $this->loggedIn()));

        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;.env', $page->body);
        $this->assertStringContainsString('203.0.113.0', $page->body);
        $this->assertStringContainsString('&lt;script&gt;alert(1)', $page->body);
        $this->assertStringNotContainsString('<script>alert(1)', $page->body);
        $this->assertStringContainsString('href="/admin/security"', $this->admin()->handle($this->req('GET', '/admin', session: $session))->body);

        $id = $this->security()->errors->all()[0]['id'];
        $res = $this->admin()->handle($this->req('POST', '/admin/security', ['csrf' => $this->csrf($session), 'do' => "resolve:$id"], $session));
        $this->assertSame('/admin/security?saved=1', $res->headers['Location']);
        $this->assertSame(0, $this->security()->errors->open());
    }

    public function testForeignFilesCanBeMovedAwayOrConfirmedInTheDashboard(): void
    {
        foreach (['a', 'b'] as $name) {
            is_dir($this->tmp . '/public/uploads') || mkdir($this->tmp . '/public/uploads', 0o755, true);
            file_put_contents($this->tmp . "/public/uploads/$name.php", $name);
        }
        $session = $this->loggedIn();
        $post = fn(array $fields): Response => $this->admin()->handle($this->req('POST', '/admin/security', ['csrf' => $this->csrf($session)] + $fields, $session));
        $body = $this->admin()->handle($this->req('GET', '/admin/security', session: $session))->body;
        $this->assertStringContainsString('public/uploads/a.php', $body);
        $this->assertStringNotContainsString('Ist von mir<span class="sr-only">: app/dateien.txt', $body);
        $list = array_column($this->security()->findings(), 'id', 'path')['app/dateien.txt'];
        $this->assertStringNotContainsString($list, $body, 'auch nicht in „Alle sind von mir“');
        $ids = array_column($this->security()->findings(), 'id', 'path');
        $this->assertMatchesRegularExpression('#nav-count">\d+#', $this->admin()->handle($this->req('GET', '/admin', session: $session))->body);

        foreach (['quarantine', 'confirm'] as $do) { // der dritte Fehlversuch folgt unten, danach wäre gesperrt
            $this->assertSame(422, $post(['do' => "$do:{$ids['public/uploads/a.php']}"])->status, 'ohne Passwort');
        }
        $this->assertFileExists($this->tmp . '/public/uploads/a.php');
        $this->assertSame(302, $post(['do' => "quarantine:{$ids['public/uploads/a.php']}", 'password' => self::PASSWORD])->status);
        $this->assertFileDoesNotExist($this->tmp . '/public/uploads/a.php');
        $this->assertSame(302, $post(['do' => "confirm:{$ids['public/uploads/b.php']},unbekannt", 'password' => self::PASSWORD])->status);
        $this->assertFileExists($this->tmp . '/public/uploads/b.php');
        $this->assertNotContains('public/uploads/b.php', array_column($this->security()->findings(), 'path'));
        $this->assertSame(422, $post(['do' => 'restore:gibt-es-nicht', 'password' => self::PASSWORD])->status);
        $this->assertStringContainsString('Das Passwort stimmt nicht', $post(['do' => 'restore:gibt-es-nicht'])->body);
    }

    public function testWhichMailsComeIsOnlyChangedWithThePassword(): void
    {
        $session = $this->loggedIn();
        $post = fn(array $fields): int => $this->admin()->handle($this->req('POST', '/admin/security', ['csrf' => $this->csrf($session), 'do' => 'mails'] + $fields, $session))->status;

        $res = $this->admin()->handle($this->req('POST', '/admin/security', ['csrf' => $this->csrf($session), 'do' => 'mails', 'digest' => '1', 'mail_password' => 'falsch'], $session));
        $this->assertSame(422, $res->status);
        $this->assertDoesNotMatchRegularExpression('/name="errors"[^>]*checked/', $res->body, 'die Auswahl bleibt stehen');
        $this->assertSame(['errors' => true, 'digest' => true], $this->security()->mails());
        $this->assertSame(302, $post(['mail_password' => self::PASSWORD, 'digest' => '1']));
        $this->assertSame(['errors' => false, 'digest' => true], $this->security()->mails());
    }

    public function testWithoutTheSecurityModelThePageDoesNotExist(): void
    {
        $session = $this->loggedIn();
        $this->assertSame(404, $this->admin(tools: false)->handle($this->req('GET', '/admin/security', session: $session))->status);
        $this->assertStringNotContainsString('href="/admin/security"', $this->admin(tools: false)->handle($this->req('GET', '/admin', session: $session))->body);
    }

    public function testSettingsPageOffersTheBackup(): void
    {
        $session = $this->loggedIn();
        $settings = $this->admin()->handle($this->req('GET', '/admin/setup', session: $session))->body;

        $this->assertStringContainsString('href="/admin/export"', $settings);
    }


    // ---------- Löschen ----------

    public function testDeletingAPostAsksFirstAndShowsWhatWillBeLost(): void
    {
        $this->blogPost('weg', 'Mein Beitrag');
        $this->assertSame(302, $this->admin()->handle($this->req('GET', '/admin/delete/weg'))->status);

        $res = $this->admin()->handle($this->req('GET', '/admin/delete/weg', session: $this->loggedIn()));

        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('Mein Beitrag', $res->body);
        $this->assertStringContainsString('nicht rückgängig', $res->body);
        $this->assertMatchesRegularExpression('#<form[^>]*action="/admin/delete/weg"[^>]*method="post"|<form[^>]*method="post"[^>]*action="/admin/delete/weg"#', $res->body);
        $this->assertLink($res->body, '/admin/edit/weg', 'Abbrechen');
        $this->assertSame(404, $this->admin()->handle($this->req('GET', '/admin/delete/gibt-es-nicht', session: $this->loggedIn()))->status);
        $this->assertNotNull($this->posts->get('weg'), 'die Rückfrage löscht noch nichts');
    }

    public function testConfirmedDeleteRemovesThePostAndClearsTheCache(): void
    {
        $this->blogPost('weg');
        $this->blogPost('bleibt');
        $this->cache->write('/x', 'alt');
        $session = $this->loggedIn();

        $bad = $this->admin()->handle($this->req('POST', '/admin/delete/weg', ['csrf' => 'falsch'], $session));
        $this->assertSame(403, $bad->status);
        $this->assertNotNull($this->posts->get('weg'));

        $res = $this->admin()->handle($this->req('POST', '/admin/delete/weg', ['csrf' => $this->csrf($session)], $session));

        $this->assertSame(302, $res->status);
        $this->assertSame('/admin?deleted=1', $res->headers['Location']);
        $this->assertNull(new PostRepository($this->tmp . '/posts')->get('weg'));
        $this->assertNotNull(new PostRepository($this->tmp . '/posts')->get('bleibt'));
        $this->assertNull($this->cache->read('/x'));
        $this->assertSame(404, $this->admin()->handle($this->req('POST', '/admin/delete/weg', ['csrf' => $this->csrf($session)], $session))->status);
    }

    public function testDeleteLinksSitInListAndEditForm(): void
    {
        $this->blogPost('a', 'Alpha');
        $session = $this->loggedIn();

        $this->assertLink($this->admin()->handle($this->req('GET', '/admin', session: $session))->body, '/admin/delete/a', 'Löschen');
        $this->assertLink($this->admin()->handle($this->req('GET', '/admin/edit/a', session: $session))->body, '/admin/delete/a', 'Löschen');
        $this->assertStringNotContainsString('/admin/delete/', $this->admin()->handle($this->req('GET', '/admin/new', session: $session))->body);
    }

    public function testPagesCanBeDeletedAfterConfirmation(): void
    {
        $this->pages->save(new Page('impressum', 'Impressum', 'Text', false, true, 0));
        $session = $this->loggedIn();

        $confirm = $this->admin()->handle($this->req('GET', '/admin/pages/delete/impressum', session: $session));
        $this->assertSame(200, $confirm->status);
        $this->assertStringContainsString('Impressum', $confirm->body);
        $this->assertLink($this->admin()->handle($this->req('GET', '/admin/pages', session: $session))->body, '/admin/pages/delete/impressum', 'Löschen');
        $this->assertLink($this->admin()->handle($this->req('GET', '/admin/pages/edit/impressum', session: $session))->body, '/admin/pages/delete/impressum', 'Löschen');

        $this->assertSame(403, $this->admin()->handle($this->req('POST', '/admin/pages/delete/impressum', ['csrf' => 'x'], $session))->status);
        $res = $this->admin()->handle($this->req('POST', '/admin/pages/delete/impressum', ['csrf' => $this->csrf($session)], $session));

        $this->assertSame('/admin/pages?deleted=1', $res->headers['Location']);
        $this->assertFalse($this->pages->exists('impressum'));
        $this->assertSame(404, $this->admin()->handle($this->req('GET', '/admin/pages/delete/impressum', session: $session))->status);
    }

    public function testAnUnusedImageCanBeDeleted(): void
    {
        $media = new Media($this->tmp . '/uploads');
        $name = $media->store($this->upload()['tmp_name'], 'frei.png');
        $session = $this->loggedIn();

        $confirm = $this->admin()->handle($this->req('GET', "/admin/media/delete/$name", session: $session));
        $this->assertStringContainsString("action=\"/admin/media/delete/$name\"", $confirm->body);
        $this->assertLink($this->admin()->handle($this->req('GET', '/admin/media', session: $session))->body, "/admin/media/delete/$name", 'Löschen');

        $res = $this->admin()->handle($this->req('POST', "/admin/media/delete/$name", ['csrf' => $this->csrf($session)], $session));

        $this->assertSame('/admin/media?deleted=1', $res->headers['Location']);
        $this->assertFalse($media->exists($name));
    }

    public function testAnImageInUseCannotBeDeletedAndTheUsersAreNamed(): void
    {
        $media = new Media($this->tmp . '/uploads');
        $cover = $media->store($this->upload()['tmp_name'], 'titel.png');
        $inline = $media->store($this->upload()['tmp_name'], 'mitten.png');
        $onPage = $media->store($this->upload()['tmp_name'], 'seite.png');
        $this->posts->save(new Post('a', 'Beitrag mit Titelbild', new \DateTimeImmutable('2026-06-01 10:00'), null, [], '', true, 'x', '', $cover, 'Alt'));
        $this->posts->save(new Post('b', 'Beitrag mit Bild im Text', new \DateTimeImmutable('2026-06-01 10:00'), null, [], '', false, "![](/uploads/$inline-800.webp)"));
        $this->pages->save(new Page('p', 'Seite mit Bild', "![](/uploads/$onPage-800.webp)", false, false, 0));
        $session = $this->loggedIn();

        foreach ([[$cover, 'Beitrag mit Titelbild'], [$inline, 'Beitrag mit Bild im Text'], [$onPage, 'Seite mit Bild']] as [$name, $user]) {
            $confirm = $this->admin()->handle($this->req('GET', "/admin/media/delete/$name", session: $session));
            $this->assertStringContainsString($user, $confirm->body);
            $this->assertStringNotContainsString("action=\"/admin/media/delete/$name\"", $confirm->body);

            $res = $this->admin()->handle($this->req('POST', "/admin/media/delete/$name", ['csrf' => $this->csrf($session)], $session));
            $this->assertSame(422, $res->status, $name);
            $this->assertStringContainsString($user, $res->body);
            $this->assertTrue($media->exists($name), "$name darf nicht verschwinden");
        }
        $this->assertSame(404, $this->admin()->handle($this->req('GET', '/admin/media/delete/gibt-es-nicht', session: $session))->status);
    }


    public function testSettingsFormHasTheReadingAndLayoutFields(): void
    {
        $form = $this->admin()->handle($this->req('GET', '/admin/settings', session: $this->loggedIn()))->body;

        foreach (['toc_min', 'related_count', 'reading_width', 'font_size', 'body_font', 'sidebar', 'reading_time', 'show_search'] as $field) {
            $this->assertStringContainsString('name="' . $field . '"', $form, $field);
        }
        $this->assertMatchesRegularExpression('/<input[^>]*name="reading_time"[^>]*checked/', $form);
        $this->assertMatchesRegularExpression('/<option value="70" selected/', $form);
    }

    public function testSettingsNeedThePasswordAndKeepWhatWasTyped(): void
    {
        $session = $this->loggedIn();
        $res = $this->admin()->handle($this->req('POST', '/admin/settings', $this->settingsForm($session, ['password' => 'falsch']), $session, files: ['logo_file' => $this->upload('Marke.png')]));

        $this->assertSame(422, $res->status);
        $this->assertStringContainsString('Das Passwort stimmt nicht', $res->body);
        $this->assertStringContainsString('Neuer Titel', $res->body);
        $this->assertStringNotContainsString('falsch', $res->body);
        $this->assertFileDoesNotExist($this->tmp . '/settings.json');
        $this->assertSame([], glob($this->tmp . '/uploads/*'), 'auch das Logo wird nicht abgelegt');
    }

    public function testUncheckedBoxesAreSavedAsOff(): void
    {
        $session = $this->loggedIn();
        $post = $this->settingsForm($session);
        unset($post['reading_time'], $post['show_search']);

        $this->assertSame(302, $this->admin()->handle($this->req('POST', '/admin/settings', $post, $session))->status);

        $saved = new Settings($this->tmp . '/settings.json', ['title' => 'x', 'tagline' => 'x', 'per_page' => 10])->all();
        $this->assertFalse($saved['reading_time']);
    }

    public function testEditorIsAlwaysOnEvenIfAnOldSettingsFileSaysOff(): void
    {
        file_put_contents($this->tmp . '/settings.json', '{"editor": false}');
        foreach (['/admin/new' => 'markdown', '/admin/pages/new' => 'markdown', '/admin/code' => 'css'] as $path => $language) {
            $body = $this->admin()->handle($this->req('GET', $path, session: $this->loggedIn()))->body;
            $this->assertStringContainsString("data-editor=\"$language\"", $body);
            $this->assertStringContainsString('/assets/editor.js', $body);
        }
        $this->assertStringNotContainsString('name="editor"', $this->admin()->handle($this->req('GET', '/admin/settings', session: $this->loggedIn()))->body);
    }


    // ---------- Eigener Code ----------

    public function testCodePageNeedsLoginAndShowsBothEditors(): void
    {
        $this->assertSame(302, $this->admin()->handle($this->req('GET', '/admin/code'))->status);

        $res = $this->admin()->handle($this->req('GET', '/admin/code', session: $this->loggedIn()));

        $this->assertSame(200, $res->status);
        $this->assertMatchesRegularExpression('/<textarea[^>]*id="css"[^>]*name="css"[^>]*data-editor="css"|<textarea[^>]*name="css"[^>]*data-editor="css"/', $res->body);
        $this->assertMatchesRegularExpression('/<textarea[^>]*name="js"[^>]*data-editor="javascript"/', $res->body);
        $this->assertMatchesRegularExpression('#<label[^>]*for="css"[^>]*>[^<]*CSS#', $res->body);
        $this->assertMatchesRegularExpression('#<label[^>]*for="js"[^>]*>[^<]*JavaScript#', $res->body);
        $this->assertStringContainsString('/assets/editor.js', $res->body);
        $this->assertLink($this->admin()->handle($this->req('GET', '/admin', session: $this->loggedIn()))->body, '/admin/code', 'Custom Code');
    }

    public function testSavingCodeWritesBothFilesAndClearsTheCache(): void
    {
        $session = $this->loggedIn();
        $this->cache->write('/', 'alt');

        $res = $this->admin()->handle($this->req('POST', '/admin/code', ['csrf' => $this->csrf($session), 'css' => "a{color:red}\r\n", 'js' => 'console.log(1)', 'password' => self::PASSWORD], $session));

        $this->assertSame(302, $res->status);
        $this->assertSame('/admin/code?saved=1', $res->headers['Location']);
        $this->assertSame("a{color:red}\n", new CustomCode($this->tmp . '/assets')->get('css'));
        $this->assertSame('console.log(1)', new CustomCode($this->tmp . '/assets')->get('js'));
        $this->assertNull($this->cache->read('/'));
        $this->assertStringContainsString('role="status"', $this->admin()->handle($this->req('GET', '/admin/code', query: ['saved' => '1'], session: $session))->body);
        $this->assertStringContainsString('a{color:red}', $this->admin()->handle($this->req('GET', '/admin/code', session: $session))->body);
    }

    public function testCustomCodeNeedsThePasswordAndKeepsWhatWasTyped(): void
    {
        $session = $this->loggedIn();
        $res = $this->admin()->handle($this->req('POST', '/admin/code', ['csrf' => $this->csrf($session), 'css' => 'a{color:blue}', 'js' => '', 'password' => 'falsch'], $session));

        $this->assertSame(422, $res->status);
        $this->assertStringContainsString('a{color:blue}', $res->body);
        $this->assertSame('', new CustomCode($this->tmp . '/assets')->get('css'));
    }

    public function testCodeSaveNeedsAValidCsrfToken(): void
    {
        $res = $this->admin()->handle($this->req('POST', '/admin/code', ['csrf' => 'falsch', 'css' => 'a{}', 'js' => ''], $this->loggedIn()));

        $this->assertSame(403, $res->status);
        $this->assertSame('', new CustomCode($this->tmp . '/assets')->get('css'));
    }

    public function testTooLargeCodeShowsTheErrorAndKeepsTheEntry(): void
    {
        $session = $this->loggedIn();
        $big = str_repeat('a', 100_001);

        $res = $this->admin()->handle($this->req('POST', '/admin/code', ['csrf' => $this->csrf($session), 'css' => $big, 'js' => 'ok();'], $session));

        $this->assertSame(422, $res->status);
        $this->assertMatchesRegularExpression('#role="alert".*CSS#s', $res->body);
        $this->assertStringContainsString('aria-invalid="true"', $res->body);
        $this->assertSame('', new CustomCode($this->tmp . '/assets')->get('css'));
        $this->assertSame('', new CustomCode($this->tmp . '/assets')->get('js'), 'bei einem Fehler wird nichts davon gespeichert');
    }


    // ---------- Editor: Vorschau und Bildliste ----------

    public function testPreviewRendersMarkdownAsAFragment(): void
    {
        $session = $this->loggedIn();

        $res = $this->admin()->handle($this->req('POST', '/admin/preview', ['csrf' => $this->csrf($session), 'body' => "## Hallo\n\n**fett** <script>alert(1)</script>"], $session));

        $this->assertSame(200, $res->status);
        $this->assertStringStartsWith('text/html', $res->headers['Content-Type']);
        $this->assertStringContainsString('<h2', $res->body);
        $this->assertStringContainsString('<strong>fett</strong>', $res->body);
        $this->assertStringNotContainsString('<script', $res->body);
        $this->assertStringNotContainsString('<html', $res->body);
    }

    public function testPreviewNeedsLoginAndCsrf(): void
    {
        $this->assertSame(302, $this->admin()->handle($this->req('POST', '/admin/preview', ['csrf' => 'x', 'body' => 'a']))->status);
        $this->assertSame(403, $this->admin()->handle($this->req('POST', '/admin/preview', ['csrf' => 'falsch', 'body' => 'a'], $this->loggedIn()))->status);
        $this->assertSame(405, $this->admin()->handle($this->req('GET', '/admin/preview', session: $this->loggedIn()))->status);
    }

    public function testEditorGetsPreviewAddressAndTheMediaListOnPostAndPageForms(): void
    {
        $media = new Media($this->tmp . '/uploads');
        $name = $media->store($this->upload()['tmp_name'], 'Urlaub.png');
        $session = $this->loggedIn();

        foreach (['/admin/new', '/admin/pages/new'] as $path) {
            $body = $this->admin()->handle($this->req('GET', $path, session: $session))->body;

            $this->assertMatchesRegularExpression('/<textarea[^>]*data-preview="\/admin\/preview"/', $body, $path);
            preg_match('/data-media="([^"]*)"/', $body, $m);
            $list = json_decode(html_entity_decode($m[1] ?? '[]'), true);
            $this->assertSame($name, $list[0]['name'] ?? null, $path);
            $this->assertStringStartsWith("/uploads/$name-", $list[0]['src'] ?? '', $path);
        }
    }

    public function testMediaListIsEmptyWithoutImages(): void
    {
        $body = $this->admin()->handle($this->req('GET', '/admin/new', session: $this->loggedIn()))->body;

        $this->assertStringContainsString('data-media="[]"', $body);
    }


    // ---------- Speichern bleibt im Formular ----------

    public function testSavingStaysInTheFormAndConfirmsWithALinkToThePost(): void
    {
        $this->blogPost('a', 'Alpha');
        $session = $this->loggedIn();

        $body = $this->admin()->handle($this->req('GET', '/admin/edit/a', session: $session, query: ['saved' => '1']))->body;

        $this->assertMatchesRegularExpression('#role="status".*?Gespeichert#s', $body);
        $this->assertLink($body, '/blog/a', 'Beitrag ansehen');
        $this->assertStringNotContainsString('role="status"', $this->admin()->handle($this->req('GET', '/admin/edit/a', session: $session))->body);
    }

    public function testSavedDraftHasNoPublicLink(): void
    {
        $this->posts->save(new Post('entwurf', 'Entwurf', new \DateTimeImmutable('2026-01-01 10:00'), null, [], '', true, 'x'));

        $body = $this->admin()->handle($this->req('GET', '/admin/edit/entwurf', session: $this->loggedIn(), query: ['saved' => '1']))->body;

        $this->assertStringContainsString('Gespeichert', $body);
        $this->assertStringNotContainsString('href="/blog/entwurf"', $body);
    }

    public function testSavingAPageStaysInTheFormToo(): void
    {
        $session = $this->loggedIn();

        $res = $this->admin()->handle($this->req('POST', '/admin/pages/save', ['csrf' => $this->csrf($session), 'title' => 'Impressum', 'slug' => '', 'body' => 'x', 'order' => '0'], $session));

        $this->assertSame('/admin/pages/edit/impressum?saved=1', $res->headers['Location']);
        $this->assertMatchesRegularExpression('#role="status"#', $this->admin()->handle($this->req('GET', '/admin/pages/edit/impressum', session: $session, query: ['saved' => '1']))->body);
    }

    public function testAPostCannotTakeTheAddressOfAPage(): void
    {
        $this->pages->save(new Page('impressum', 'Impressum', 'x', false, true, 0));
        $session = $this->loggedIn();

        $res = $this->admin()->handle($this->req('POST', '/admin/save', $this->form($session, ['title' => 'Impressum', 'slug' => 'impressum']), $session));

        $this->assertSame(422, $res->status);
        $this->assertStringContainsString('schon vergeben', $res->body);
        $this->assertNull($this->posts->get('impressum'));
    }


    // ---------- Beitragsliste: Suche, Filter, Sortierung ----------

    private function listRows(string $query): string
    {
        parse_str($query, $params);
        $body = $this->admin()->handle($this->req('GET', '/admin', session: $this->loggedIn(), query: $params))->body;
        preg_match('#<tbody.*?</tbody>#s', $body, $m);

        return $m[0] ?? '';
    }

    public function testListIsFilteredByATextSearchOverTitleCategoryAndTags(): void
    {
        $this->blogPost('a', 'Alpha');
        $this->posts->save(new Post('b', 'Beta', new \DateTimeImmutable('2026-06-02 10:00'), null, ['reisen'], '', false, 'x', 'Urlaub'));

        $this->assertStringContainsString('Alpha', $this->listRows('q=alp'));
        $this->assertStringNotContainsString('Beta', $this->listRows('q=alp'));
        $this->assertStringContainsString('Beta', $this->listRows('q=urlaub'), 'Kategorie');
        $this->assertStringContainsString('Beta', $this->listRows('q=REISEN'), 'Tag, ohne Groß-/Kleinschreibung');
        $this->assertStringContainsString('Alpha', $this->listRows('q=php'), 'Tag aus blogPost()');
    }

    public function testListIsFilteredByStatus(): void
    {
        $this->blogPost('live', 'Live');
        $this->blogPost('skizze', 'Skizze', draft: true);
        $this->posts->save(new Post('bald', 'Bald', new \DateTimeImmutable('2030-01-01 10:00'), null, [], '', false, 'x'));

        $draft = $this->listRows('status=draft');
        $this->assertStringContainsString('Skizze', $draft);
        $this->assertStringNotContainsString('Live', $draft);
        $this->assertStringContainsString('Bald', $this->listRows('status=scheduled'));
        $this->assertStringNotContainsString('Bald', $this->listRows('status=published'));
        $this->assertStringContainsString('Live', $this->listRows('status=published'));
        $this->assertStringContainsString('Live', $this->listRows('status=quatsch'), 'unbekannter Status heißt: alle');
    }

    public function testListCanBeSortedByTitleAndByDate(): void
    {
        $this->posts->save(new Post('z', 'Zebra', new \DateTimeImmutable('2026-06-03 10:00'), null, [], '', false, 'x'));
        $this->posts->save(new Post('a', 'Alpha', new \DateTimeImmutable('2026-06-01 10:00'), null, [], '', false, 'x'));

        $this->assertLessThan(strpos($this->listRows(''), 'Alpha'), strpos($this->listRows(''), 'Zebra'), 'Standard: neueste zuerst');
        $this->assertLessThan(strpos($this->listRows('sort=date-asc'), 'Zebra'), strpos($this->listRows('sort=date-asc'), 'Alpha'));
        $this->assertLessThan(strpos($this->listRows('sort=title'), 'Zebra'), strpos($this->listRows('sort=title'), 'Alpha'));
    }

    public function testListShowsAViewLinkOnlyForPublishedPostsAndAFilterForm(): void
    {
        $this->blogPost('live', 'Live');
        $this->blogPost('skizze', 'Skizze', draft: true);
        $body = $this->admin()->handle($this->req('GET', '/admin', session: $this->loggedIn()))->body;

        $this->assertLink($body, '/blog/live', 'Ansehen');
        $this->assertStringNotContainsString('href="/blog/skizze"', $body);
        $this->assertMatchesRegularExpression('#<form[^>]*role="search"[^>]*method="get"|<form[^>]*method="get"[^>]*role="search"#', $body);
        $this->assertMatchesRegularExpression('#<label[^>]*for="q"#', $body);
        $this->assertMatchesRegularExpression('#<select[^>]*name="sort"#', $body);
    }

    public function testAnEmptyResultSaysSoAndOffersToResetTheFilter(): void
    {
        $this->blogPost('a', 'Alpha');
        $body = $this->admin()->handle($this->req('GET', '/admin', session: $this->loggedIn(), query: ['q' => 'gibtsnicht']))->body;

        $this->assertStringContainsString('Keine Beiträge gefunden', $body);
        $this->assertLink($body, '/admin', 'Filter zurücksetzen');
    }


    // ---------- Passwort ändern, Fehlerfall Einstellungen, Bildliste ----------

    public function testPasswordPageChangesThePassword(): void
    {
        $this->auth()->setup('alex', 'alex@example.org', 'ein-langes-passwort-123');
        $session = $this->loggedIn();

        $this->assertSame(302, $this->admin()->handle($this->req('GET', '/admin/password'))->status);
        $this->assertMatchesRegularExpression('#<input[^>]*type="password"[^>]*name="current"[^>]*autocomplete="current-password"#', $this->admin()->handle($this->req('GET', '/admin/password', session: $session))->body);

        $bad = $this->admin()->handle($this->req('POST', '/admin/password', ['csrf' => $this->csrf($session), 'current' => 'falsch-falsch-123', 'new' => 'ein-neues-passwort-456', 'confirm' => 'ein-neues-passwort-456'], $session));
        $this->assertSame(422, $bad->status);
        $this->assertStringContainsString('stimmt nicht', $bad->body);

        $mismatch = $this->admin()->handle($this->req('POST', '/admin/password', ['csrf' => $this->csrf($session), 'current' => 'ein-langes-passwort-123', 'new' => 'ein-neues-passwort-456', 'confirm' => 'anders-anders-123'], $session));
        $this->assertSame(422, $mismatch->status);
        $this->assertStringContainsString('stimmen nicht überein', $mismatch->body);

        $ok = $this->admin()->handle($this->req('POST', '/admin/password', ['csrf' => $this->csrf($session), 'current' => 'ein-langes-passwort-123', 'new' => 'ein-neues-passwort-456', 'confirm' => 'ein-neues-passwort-456'], $session));
        $this->assertSame('/admin/confirm', $ok->headers['Location']);
        $this->assertSame('alex@example.org', $this->mails[0][0]);
        $this->assertStringNotContainsString('ein-neues-passwort-456', $this->mails[0][2]);
        $page = $this->admin()->handle($this->req('GET', '/admin/confirm', session: $session))->body;
        $this->assertMatchesRegularExpression('#<label for="code"[^>]*>Code aus der Mail</label>#', $page);
        $this->assertStringContainsString('alex@example.org', $page);

        $wrong = $this->admin()->handle($this->req('POST', '/admin/confirm', ['csrf' => $this->csrf($session), 'code' => 'AAAA-AAAA-AAAA'], $session));
        $this->assertSame(422, $wrong->status);
        $this->assertSame(403, $this->admin()->handle($this->req('POST', '/admin/confirm', ['csrf' => 'x', 'code' => 'x'], $session))->status);

        $this->assertSame('/admin/password?saved=1', $this->confirmByMail($session)->headers['Location'] ?? '');
        $this->assertSame([], $this->auth()->requestPasswordChange('ein-neues-passwort-456', 'noch-ein-passwort-789', '3.3.3.3', self::NOW)[0]);
    }

    public function testNothingChangesWhenTheMailCannotBeSent(): void
    {
        $this->mailWorks = false;
        $session = $this->loggedIn();
        $res = $this->admin()->handle($this->req('POST', '/admin/password', ['csrf' => $this->csrf($session), 'current' => self::PASSWORD, 'new' => 'ein-neues-passwort-456', 'confirm' => 'ein-neues-passwort-456'], $session));

        $this->assertSame(502, $res->status);
        $this->assertStringContainsString('Die Mail konnte nicht verschickt werden', $res->body);
        $this->assertNull($this->auth()->pendingChange(self::NOW));
    }

    public function testConfirmPageNeedsLoginAndAPendingChange(): void
    {
        $this->assertSame('/admin/login', $this->admin()->handle($this->req('GET', '/admin/confirm'))->headers['Location'] ?? '');
        $this->assertSame('/admin/setup', $this->admin()->handle($this->req('GET', '/admin/confirm', session: $this->loggedIn()))->headers['Location'] ?? '');
    }

    public function testPasswordChangeNeedsCsrfAndSettingsLinksToIt(): void
    {
        $session = $this->loggedIn();

        $this->assertSame(403, $this->admin()->handle($this->req('POST', '/admin/password', ['csrf' => 'x', 'current' => 'a', 'new' => 'b', 'confirm' => 'b'], $session))->status);
        $this->assertLink($this->admin()->handle($this->req('GET', '/admin/setup', session: $session))->body, '/admin/password', 'Passwort ändern');
    }

    public function testRejectedSettingsKeepUncheckedBoxesUnchecked(): void
    {
        $session = $this->loggedIn();
        $post = $this->settingsForm($session, ['title' => '']);
        unset($post['reading_time'], $post['show_search']);

        $res = $this->admin()->handle($this->req('POST', '/admin/settings', $post, $session));

        $this->assertSame(422, $res->status);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*name="reading_time"[^>]*checked/', $res->body);
    }

    public function testNonEditorPagesDoNotCarryTheMediaList(): void
    {
        new Media($this->tmp . '/uploads')->store($this->upload()['tmp_name'], 'a.png');

        $this->assertStringNotContainsString('data-media="[{', $this->admin()->handle($this->req('GET', '/admin/settings', session: $this->loggedIn()))->body);
    }


    // ---------- Vorschau eines Beitrags ----------

    public function testDraftPreviewRendersThePublicPageForLoggedInAdminsOnly(): void
    {
        $this->blogPost('skizze', 'Skizze', draft: true);
        $preview = fn(string $slug): ?\Blocc\Core\Response => $slug === 'skizze' ? new \Blocc\Core\Response(200, '<p>öffentliche Ansicht</p>', ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store']) : null;

        $this->assertSame(302, $this->admin(preview: $preview)->handle($this->req('GET', '/admin/vorschau/skizze'))->status);
        $res = $this->admin(preview: $preview)->handle($this->req('GET', '/admin/vorschau/skizze', session: $this->loggedIn()));

        $this->assertSame(200, $res->status);
        $this->assertSame('<p>öffentliche Ansicht</p>', $res->body);
        $this->assertSame(404, $this->admin(preview: $preview)->handle($this->req('GET', '/admin/vorschau/gibt-es-nicht', session: $this->loggedIn()))->status);
        $this->assertSame(404, $this->admin()->handle($this->req('GET', '/admin/vorschau/skizze', session: $this->loggedIn()))->status, 'ohne Vorschau-Funktion 404');
    }

    public function testPreviewLinksAppearInListAndEditForm(): void
    {
        $this->blogPost('skizze', 'Skizze', draft: true);
        $session = $this->loggedIn();

        $this->assertLink($this->admin()->handle($this->req('GET', '/admin', session: $session))->body, '/admin/vorschau/skizze', 'Vorschau');
        $this->assertLink($this->admin()->handle($this->req('GET', '/admin/edit/skizze', session: $session))->body, '/admin/vorschau/skizze', 'Vorschau');
        $this->assertStringNotContainsString('/admin/vorschau/', $this->admin()->handle($this->req('GET', '/admin/new', session: $session))->body);
    }


    // ---------- Orientierung und kompakte Bedienung ----------

    private function currentLinks(string $html): array
    {
        preg_match_all('#<a[^>]*aria-current="page"[^>]*>(.*?)</a>#s', $html, $m);

        return array_map(fn(string $t) => trim(strip_tags($t)), $m[1]);
    }

    public function testTheCurrentAdminSectionIsMarkedInTheNavigation(): void
    {
        $session = $this->loggedIn();
        $this->blogPost('a');
        $this->pages->save(new Page('p', 'P', 'x', false, false, 0));

        foreach ([
            '/admin' => 'Beiträge', '/admin/edit/a' => 'Beiträge', '/admin/new' => 'Neuer Beitrag', '/admin/pages' => 'Seiten', '/admin/pages/edit/p' => 'Seiten',
            '/admin/media' => 'Medien', '/admin/code' => 'Custom Code', '/admin/settings' => 'Einstellungen', '/admin/setup' => 'Setup', '/admin/mail' => 'Setup', '/admin/password' => 'Setup', '/admin/totp' => 'Setup', '/admin/profile' => 'Profil',
        ] as $path => $label) {
            $this->assertSame([$label], $this->currentLinks($this->admin()->handle($this->req('GET', $path, session: $session))->body), $path);
        }
    }

    public function testStatusTabsLinkToTheMatchingList(): void
    {
        $this->blogPost('a');
        $body = $this->admin()->handle($this->req('GET', '/admin', session: $this->loggedIn()))->body;

        $this->assertLink($body, '/admin?status=draft', 'Entwürfe');
        $this->assertLink($body, '/admin?status=scheduled', 'Geplant');
        $this->assertLink($body, '/admin?status=published', 'Veröffentlicht');
        $this->assertLink($body, '/admin', 'Alle');
    }

    public function testAdminPagesHaveABackToTopLink(): void
    {
        $body = $this->admin()->handle($this->req('GET', '/admin/settings', session: $this->loggedIn()))->body;

        $this->assertMatchesRegularExpression('#<a href="\#top" x-data="totop"[^>]*>.*?<span class="sr-only">Nach oben</span></a>#s', $body);
    }

    public function testFloatingBlogButtonAndLoginMarkerForTheBlog(): void
    {
        $in = $this->admin()->handle($this->req('GET', '/admin/settings', session: $this->loggedIn()))->body;
        $this->assertMatchesRegularExpression('#<a href="/" class="float-link">.*?Blog</a>#', $in);
        $this->assertStringContainsString('data-admin="1"', $in);

        $out = $this->admin()->handle($this->req('GET', '/admin/login'))->body;
        $this->assertStringNotContainsString('float-link', $out);
        $this->assertStringContainsString('data-admin="0"', $out);
    }

    public function testOnlyUnpublishedPostsCarryABadge(): void
    {
        $this->blogPost('live');
        $this->blogPost('skizze', draft: true);
        $body = $this->admin()->handle($this->req('GET', '/admin', session: $this->loggedIn()))->body;

        $this->assertSame(2, preg_match_all('#class="badge badge-draft"#', $body), 'beim Entwurf: auf dem Handy unter dem Titel, sonst in der Spalte');
        $this->assertSame(2, preg_match_all('#class="badge #', $body));
    }

    public function testDraftCheckboxLivesInTheSidePanelAndTheStickyBarIsJustCancelAndSave(): void
    {
        $this->blogPost('a');
        $body = $this->admin()->handle($this->req('GET', '/admin/edit/a', session: $this->loggedIn()))->body;

        preg_match('#<aside.*?</aside>#s', $body, $aside);
        preg_match('#<div class="action-bar.*?</div>\s*</form>#s', $body, $bar);

        $this->assertStringContainsString('name="draft"', $aside[0] ?? '');
        $this->assertStringContainsString('/admin/delete/a', $aside[0] ?? '');
        $this->assertStringNotContainsString('name="draft"', $bar[0] ?? '');
        $this->assertStringNotContainsString('/admin/delete/', $bar[0] ?? '');
        $this->assertStringContainsString('Speichern', $bar[0] ?? '');
    }

    public function testPostTableHidesLessImportantColumnsOnSmallScreens(): void
    {
        $this->blogPost('a');
        $body = $this->admin()->handle($this->req('GET', '/admin', session: $this->loggedIn()))->body;

        $this->assertMatchesRegularExpression('#<th[^>]*hidden[^>]*md:table-cell[^>]*>Kategorie#', $body);
        $this->assertMatchesRegularExpression('#<th[^>]*hidden[^>]*sm:table-cell[^>]*>Datum#', $body);
        $this->assertStringContainsString('class="relative overflow-x-auto', $body, 'sr-only-Texte dürfen die Seite nicht verbreitern');
    }

    public function testPageFormHasNoNestedCardsAndTheSameSidePanelLayoutAsPosts(): void
    {
        $body = $this->admin()->handle($this->req('GET', '/admin/pages/new', session: $this->loggedIn()))->body;

        $this->assertStringContainsString('<aside', $body);
        $this->assertMatchesRegularExpression('#<aside.*name="nav".*name="footer".*</aside>#s', $body);
    }

    // ---------- Bedienung: Passwortseite, Warnung bei ungespeicherten Änderungen ----------

    public function testPasswordPageGuidesTheInputLive(): void
    {
        $body = $this->admin()->handle($this->req('GET', '/admin/password', session: $this->loggedIn()))->body;

        $this->assertStringContainsString('x-data="password"', $body);
        $this->assertSame(3, substr_count($body, 'x-data="reveal"'), 'je Feld ein Anzeigen-Knopf');
        $this->assertSame(3, preg_match_all('#<button type="button"[^>]*@click="toggle"[^>]*>.*?Passwort anzeigen#s', $body), 'Knöpfe mit Text für Screenreader');
        $this->assertMatchesRegularExpression('#id="new"[^>]*minlength="12"#', $body);
        $this->assertSame(2, substr_count($body, 'autocomplete="new-password"'));
        $this->assertSame(1, substr_count($body, 'autocomplete="current-password"'));
        $this->assertMatchesRegularExpression('#aria-live="polite"#', $body);
        $this->assertStringContainsString('Mindestens 12 Zeichen', $body);
        $this->assertStringContainsString(':disabled="blocked"', $body);
    }

    public function testLongTitlesAndSlugsNeverBreakSaving(): void
    {
        $session = $this->loggedIn();
        $long = str_repeat('Sehr langer Titel ', 20);
        foreach (['/admin/save' => ['date' => '2027-01-01T10:00'], '/admin/pages/save' => []] as $path => $extra) {
            $post = ['csrf' => $this->csrf($session), 'title' => $long . $path, 'body' => 'x'] + $extra;
            $this->assertSame(302, $this->admin()->handle($this->req('POST', $path, ['title' => $path . $long] + $post, $session))->status, $path);
            $res = $this->admin()->handle($this->req('POST', $path, $post + ['slug' => str_repeat('a', 201)], $session));
            $this->assertSame(422, $res->status, $path);
            $this->assertStringContainsString('höchstens 200 Zeichen', $res->body);
        }
    }

    public function testErrorsTakeTheFocusOnLoad(): void
    {
        $session = $this->loggedIn();
        $body = $this->admin()->handle($this->req('POST', '/admin/save', ['csrf' => $this->csrf($session)], $session))->body;

        $this->assertMatchesRegularExpression('#<div role="alert" tabindex="-1" autofocus#', $body);
    }

    public function testListActionsNameTheirPost(): void
    {
        $this->posts->save(new Post('a', 'Erster Beitrag', new \DateTimeImmutable('2026-01-01'), null, [], '', false, 'x'));
        $body = $this->admin()->handle($this->req('GET', '/admin', session: $this->loggedIn()))->body;

        foreach (['Ansehen', 'Duplizieren', 'Löschen'] as $action) {
            $this->assertStringContainsString("<span class=\"sr-only\">$action: Erster Beitrag</span>", $body);
        }
    }

    public function testFormsWarnBeforeLeavingWithUnsavedChanges(): void
    {
        $this->blogPost('a');
        $session = $this->loggedIn();

        foreach (['/admin/new', '/admin/edit/a', '/admin/pages/new', '/admin/profile', '/admin/settings', '/admin/password', '/admin/code'] as $path) {
            $this->assertStringContainsString('x-data="dirty"', $this->admin()->handle($this->req('GET', $path, session: $session))->body, $path);
        }
    }

    // ---------- Profilbild ----------

    public function testProfileHasAnAvatarUploadAndStoresItInTheProfile(): void
    {
        $session = $this->loggedIn();
        $page = $this->admin()->handle($this->req('GET', '/admin/profile', session: $session))->body;
        $this->assertStringContainsString('enctype="multipart/form-data"', $page);
        $this->assertStringContainsString('name="avatar_file"', $page);

        $res = $this->admin()->handle($this->req('POST', '/admin/profile', ['csrf' => $this->csrf($session), 'author' => 'Alex'], $session, files: ['avatar_file' => $this->upload('Ich.png')]));

        $this->assertSame(302, $res->status);
        $avatar = new Settings($this->tmp . '/settings.json', ['title' => 'x', 'tagline' => 'x', 'per_page' => 10])->all()['avatar'];
        $this->assertMatchesRegularExpression('/^ich-[a-f0-9]{8}$/', $avatar);
        $this->assertTrue(new Media($this->tmp . '/uploads')->exists($avatar));
        $this->assertStringContainsString('/uploads/' . $avatar . '-', $this->admin()->handle($this->req('GET', '/admin/profile', session: $session))->body);
    }

    public function testSavingTheProfileWithoutAFileKeepsTheAvatarAndRemoveClearsIt(): void
    {
        $session = $this->loggedIn();
        $post = ['csrf' => $this->csrf($session), 'author' => 'Alex'];
        $this->admin()->handle($this->req('POST', '/admin/profile', $post, $session, files: ['avatar_file' => $this->upload('Ich.png')]));
        $read = fn(): string => new Settings($this->tmp . '/settings.json', ['title' => 'x', 'tagline' => 'x', 'per_page' => 10])->all()['avatar'];
        $avatar = $read();

        $this->admin()->handle($this->req('POST', '/admin/profile', $post, $session));
        $this->assertSame($avatar, $read());

        $this->admin()->handle($this->req('POST', '/admin/profile', $post + ['avatar_remove' => '1'], $session));
        $this->assertSame('', $read());
    }

    public function testBrokenAvatarFileIsRejectedAndTheAvatarIsProtectedFromDeletion(): void
    {
        $session = $this->loggedIn();
        $post = ['csrf' => $this->csrf($session), 'author' => 'Alex'];

        $bad = $this->admin()->handle($this->req('POST', '/admin/profile', $post, $session, files: ['avatar_file' => $this->upload('x.png', false)]));
        $this->assertSame(422, $bad->status);
        $this->assertStringContainsString('kein unterstütztes Bild', $bad->body);

        $this->admin()->handle($this->req('POST', '/admin/profile', $post, $session, files: ['avatar_file' => $this->upload('Ich.png')]));
        $name = new Media($this->tmp . '/uploads')->all()[0]['name'];
        $del = $this->admin()->handle($this->req('POST', '/admin/media/delete/' . $name, ['csrf' => $this->csrf($session)], $session));
        $this->assertSame(422, $del->status);
        $this->assertStringContainsString('Profilbild', $del->body);
    }

    // ---------- Seitenleiste einklappen ----------

    public function testTheSidebarCanBeCollapsedAndEveryEntryKeepsItsName(): void
    {
        $body = $this->admin()->handle($this->req('GET', '/admin', session: $this->loggedIn()))->body;
        preg_match('#<header class="admin-side.*?</header>#s', $body, $m);

        $this->assertMatchesRegularExpression('#<button type="button" x-data="rail" @click="toggle" :aria-expanded="open" aria-controls="admin-nav"#', $m[0]);
        $this->assertSame(preg_match_all('#class="nav-item#', $m[0]), preg_match_all('#<span class="nav-label">[^<]+</span>#', $m[0]), 'eingeklappt bleibt der Name für Screenreader');
        $this->assertStringContainsString('id="panel-left"', (string) file_get_contents(__DIR__ . '/../public/assets/icons.svg'));
    }

    // ---------- Zwei-Faktor-Anmeldung ----------

    public function testTotpCanBeTurnedOffAndOnAgainInTheAdmin(): void
    {
        $session = $this->loggedIn();
        $post = ['csrf' => $this->csrf($session), 'password' => self::PASSWORD];
        $send = fn(array $extra): \Blocc\Core\Response => $this->admin()->handle($this->req('POST', '/admin/totp', $extra + $post, $session));
        $get = fn(string $path, ?Session $s = null): string => $this->admin()->handle($this->req('GET', $path, session: $s))->body;
        $this->assertStringContainsString('name="code"', $get('/admin/login'));
        $this->assertStringContainsString('name="recovery"', $get('/admin/login'));
        $this->assertStringContainsString('href="/admin/totp"', $get('/admin/setup', $session));
        $this->assertStringContainsString('Noch 10 Recovery-Codes', $get('/admin/totp', $session));

        $code = Totp::code($this->secret, self::NOW);
        $this->assertSame(403, $send(['csrf' => 'x', 'code' => $code])->status);
        $this->assertSame(422, $send([])->status, 'das Passwort allein reicht nicht');
        $off = $send(['code' => $code]);
        $this->assertSame('/admin/totp?saved=1', $off->headers['Location'] ?? '');
        $this->assertTrue($session->regenerate, 'neue Session-ID nach der Änderung');
        $this->assertStringNotContainsString('name="code"', $get('/admin/login'), 'ohne Zwei-Faktor kein Code-Feld');

        preg_match('#<code[^>]*>([A-Z2-7]{32})</code>#', $get('/admin/totp', $session), $m);
        $secret = $m[1] ?? '';
        $this->assertMatchesRegularExpression('#<svg[^>]*role="img" aria-label="QR-Code#', $get('/admin/totp', $session));
        $this->assertStringContainsString($secret, $get('/admin/totp', $session), 'Neuladen ändert den Schlüssel nicht');
        $bad = $send(['code' => '000000']);
        $this->assertSame(422, $bad->status);
        $this->assertStringContainsString($secret, $bad->body, 'nach einem Tippfehler gilt derselbe Schlüssel');

        $on = $send(['code' => Totp::code($secret, self::NOW)]);
        $this->assertSame(200, $on->status);
        $this->assertSame(10, preg_match_all('#<li>[A-Z2-7]{4}-[A-Z2-7]{4}-[A-Z2-7]{4}</li>#', $on->body, $codes));
        $this->assertTrue($this->auth()->totpEnabled());
        $after = $get('/admin/totp', $session);
        $this->assertStringNotContainsString($secret, $after, 'der Schlüssel wird danach nie wieder gezeigt');
        $this->assertStringNotContainsString(strip_tags($codes[0][0]), $after, 'die Ersatzcodes auch nicht');
        $this->assertStringNotContainsString($secret, (string) json_encode($session->data));
    }

    public function testLoginWorksWithARecoveryCode(): void
    {
        $this->auth()->disableTotp(self::PASSWORD, Totp::code($this->secret, self::NOW - 30), '1.1.1.1', self::NOW - 30);
        [, $codes] = $this->auth()->enableTotp(self::PASSWORD, $this->secret, Totp::code($this->secret, self::NOW), '1.1.1.1', self::NOW);
        $session = new Session();

        $res = $this->admin()->handle($this->req('POST', '/admin/login', ['csrf' => $this->csrf($session), 'user' => 'alex', 'password' => self::PASSWORD, 'code' => '', 'recovery' => $codes[3]], $session));

        $this->assertSame('/admin', $res->headers['Location'] ?? '');
    }

    public function testChangingTheCredentialsEndsAllOtherSessions(): void
    {
        $mine = $this->loggedIn();
        $other = $this->loggedIn();
        $post = ['csrf' => $this->csrf($mine), 'current' => self::PASSWORD, 'new' => 'ein-neues-passwort-456', 'confirm' => 'ein-neues-passwort-456'];
        $this->assertSame(302, $this->admin()->handle($this->req('POST', '/admin/password', $post, $mine))->status);
        $this->confirmByMail($mine);

        $this->assertTrue($mine->regenerate);
        $this->assertSame(200, $this->admin()->handle($this->req('GET', '/admin', session: $mine))->status, 'wer ändert, bleibt angemeldet');
        $this->assertSame('/admin/login', $this->admin()->handle($this->req('GET', '/admin', session: $other))->headers['Location'] ?? '');
        $this->assertArrayNotHasKey('admin', $other->data);
    }

    public function testTheTotpPageNeedsALogin(): void
    {
        $this->assertSame('/admin/login', $this->admin()->handle($this->req('GET', '/admin/totp'))->headers['Location'] ?? '');
        $this->assertSame('/admin/login?expired=1', $this->admin()->handle($this->req('POST', '/admin/totp', ['password' => self::PASSWORD]))->headers['Location'] ?? '');
        $this->assertTrue($this->auth()->totpEnabled());
    }

    // ---------- Logo ----------

    public function testLogoIsUploadedKeptAndRemovedInTheSettings(): void
    {
        $session = $this->loggedIn();
        $settings = fn(): array => new Settings($this->tmp . '/settings.json', ['title' => 'x', 'tagline' => 'x', 'per_page' => 10])->all();
        $post = array_map(fn(mixed $v): string => is_bool($v) ? ($v ? '1' : '') : (string) $v, $settings()) + ['csrf' => $this->csrf($session), 'password' => self::PASSWORD];
        $page = $this->admin()->handle($this->req('GET', '/admin/settings', session: $session))->body;
        $this->assertMatchesRegularExpression('#<form method="post" action="/admin/settings"[^>]*enctype="multipart/form-data"#', $page);

        $res = $this->admin()->handle($this->req('POST', '/admin/settings', $post, $session, files: ['logo_file' => $this->upload('Marke.png'), 'logo_dark_file' => $this->upload('Nacht.png')]));
        $this->assertSame(302, $res->status);
        $saved = $settings();
        $this->assertMatchesRegularExpression('/^marke-[a-f0-9]{8}$/', $saved['logo']);
        $this->assertMatchesRegularExpression('/^nacht-[a-f0-9]{8}$/', $saved['logo_dark']);
        $this->assertStringContainsString("/uploads/{$saved['logo']}-", $this->admin()->handle($this->req('GET', '/admin/settings', session: $session))->body);

        $this->admin()->handle($this->req('POST', '/admin/settings', ['logo' => 'fremd'] + $post, $session));
        $this->assertSame($saved['logo'], $settings()['logo'], 'ohne neue Datei bleibt das Logo, ein Textwert zählt nicht');

        $del = $this->admin()->handle($this->req('POST', '/admin/media/delete/' . $saved['logo'], ['csrf' => $this->csrf($session)], $session));
        $this->assertSame(422, $del->status, 'ein benutztes Logo lässt sich nicht löschen');

        $this->admin()->handle($this->req('POST', '/admin/settings', $post + ['logo_remove' => '1'], $session));
        $this->assertSame('', $settings()['logo']);
        $this->assertSame($saved['logo_dark'], $settings()['logo_dark']);
    }

    public function testABrokenLogoIsRejectedAndNothingIsSaved(): void
    {
        $session = $this->loggedIn();
        $res = $this->admin()->handle($this->req('POST', '/admin/settings', ['csrf' => $this->csrf($session), 'password' => self::PASSWORD, 'title' => 'Neu'], $session, files: ['logo_file' => $this->upload('x.png', false)]));

        $this->assertSame(422, $res->status);
        $this->assertStringContainsString('kein unterstütztes Bild', $res->body);
        $this->assertFileDoesNotExist($this->tmp . '/settings.json');
    }

    // ---------- Adresse ändern, Duplizieren, Kategorien und Schlagwörter ----------

    private function editPost(string $session_csrf, array $over = []): array
    {
        return $over + ['csrf' => $session_csrf, 'edit' => '1', 'original' => 'alt', 'slug' => 'alt', 'title' => 'Titel', 'date' => '2026-06-01T10:00', 'body' => 'Text', 'tags' => 'php'];
    }

    public function testChangingTheSlugMovesThePostAndKeepsTheOldAddressAsAlias(): void
    {
        $this->blogPost('alt');
        $session = $this->loggedIn();
        $form = $this->admin()->handle($this->req('GET', '/admin/edit/alt', session: $session))->body;
        $this->assertStringContainsString('name="original" value="alt"', $form);
        $this->assertDoesNotMatchRegularExpression('#id="slug"[^>]*readonly#', $form);

        $res = $this->admin()->handle($this->req('POST', '/admin/save', $this->editPost($this->csrf($session), ['slug' => 'neu']), $session));

        $this->assertSame(302, $res->status);
        $this->assertSame('/admin/edit/neu?saved=1', $res->headers['Location']);
        $this->assertNull($this->posts->get('alt'));
        $this->assertSame(['alt'], $this->posts->get('neu')?->aliases);
    }

    public function testAPostCanMoveBackToItsFormerAddress(): void
    {
        $this->blogPost('alt');
        $session = $this->loggedIn();
        $this->admin()->handle($this->req('POST', '/admin/save', $this->editPost($this->csrf($session), ['slug' => 'neu']), $session));
        $res = $this->admin()->handle($this->req('POST', '/admin/save', $this->editPost($this->csrf($session), ['original' => 'neu']), $session));

        $this->assertSame('/admin/edit/alt?saved=1', $res->headers['Location'] ?? '');
        $this->assertSame(['neu'], $this->posts->get('alt')?->aliases);
    }

    public function testSlugChangeToATakenAddressIsRejectedAndNothingMoves(): void
    {
        $this->blogPost('alt');
        $this->blogPost('belegt');
        $session = $this->loggedIn();

        $res = $this->admin()->handle($this->req('POST', '/admin/save', $this->editPost($this->csrf($session), ['slug' => 'belegt']), $session));

        $this->assertSame(422, $res->status);
        $this->assertStringContainsString('schon vergeben', $res->body);
        $this->assertNotNull($this->posts->get('alt'));
        $this->assertSame([], $this->posts->get('belegt')?->aliases);
    }

    public function testSavingWithoutChangingTheSlugAddsNoAlias(): void
    {
        $this->blogPost('alt');
        $session = $this->loggedIn();

        $this->admin()->handle($this->req('POST', '/admin/save', $this->editPost($this->csrf($session)), $session));

        $this->assertSame([], $this->posts->get('alt')?->aliases);
    }

    public function testDuplicatingCreatesADraftCopyWithAFreeAddress(): void
    {
        $this->blogPost('a', 'Mein Beitrag');
        $session = $this->loggedIn();
        $this->assertLinkOrForm($this->admin()->handle($this->req('GET', '/admin', session: $session))->body, '/admin/duplicate/a');

        $res = $this->admin()->handle($this->req('POST', '/admin/duplicate/a', ['csrf' => $this->csrf($session)], $session));
        $this->assertSame('/admin/edit/a-kopie', $res->headers['Location']);
        $copy = $this->posts->get('a-kopie');
        $this->assertTrue($copy?->draft);
        $this->assertSame('Mein Beitrag (Kopie)', $copy?->title);
        $this->assertSame("Text\n", $copy?->body);

        $this->admin()->handle($this->req('POST', '/admin/duplicate/a', ['csrf' => $this->csrf($session)], $session));
        $this->assertNotNull($this->posts->get('a-kopie-2'));
        $this->assertSame(403, $this->admin()->handle($this->req('POST', '/admin/duplicate/a', ['csrf' => 'x'], $session))->status);
        $this->assertSame(404, $this->admin()->handle($this->req('POST', '/admin/duplicate/gibts-nicht', ['csrf' => $this->csrf($session)], $session))->status);
    }

    private function assertLinkOrForm(string $html, string $action): void
    {
        $this->assertStringContainsString('action="' . $action . '"', $html);
    }

    public function testTaxonomyPageListsCategoriesAndTagsWithCounts(): void
    {
        $this->posts->save(new Post('a', 'A', new \DateTimeImmutable('2026-06-01 10:00'), null, ['php', 'Web'], '', false, 'x', 'Küche'));
        $this->posts->save(new Post('b', 'B', new \DateTimeImmutable('2026-06-02 10:00'), null, ['php'], '', false, 'x', 'Küche'));
        $body = $this->admin()->handle($this->req('GET', '/admin/taxonomy', session: $this->loggedIn()))->body;

        $this->assertStringContainsString('Küche', $body);
        $this->assertMatchesRegularExpression('#Küche.*?2 Beiträge#s', $body);
        $this->assertMatchesRegularExpression('#php.*?2 Beiträge#s', $body);
        $this->assertStringContainsString('action="/admin/taxonomy/rename"', $body);
    }

    public function testRenamingFromTheTaxonomyPageChangesThePosts(): void
    {
        $this->posts->save(new Post('a', 'A', new \DateTimeImmutable('2026-06-01 10:00'), null, ['web'], '', false, 'x', 'Küche'));
        $session = $this->loggedIn();
        $post = fn(array $p): array => ['csrf' => $this->csrf($session)] + $p;

        $res = $this->admin()->handle($this->req('POST', '/admin/taxonomy/rename', $post(['kind' => 'category', 'from' => 'Küche', 'to' => 'Essen']), $session));
        $this->assertSame('/admin/taxonomy?saved=1', $res->headers['Location']);
        $this->assertSame('Essen', $this->posts->get('a')?->category);

        $this->admin()->handle($this->req('POST', '/admin/taxonomy/rename', $post(['kind' => 'tag', 'from' => 'web', 'to' => 'Internet']), $session));
        $this->assertSame(['Internet'], $this->posts->get('a')?->tags);

        $this->assertSame(422, $this->admin()->handle($this->req('POST', '/admin/taxonomy/rename', $post(['kind' => 'blub', 'from' => 'a', 'to' => 'b']), $session))->status);
        $this->assertSame(403, $this->admin()->handle($this->req('POST', '/admin/taxonomy/rename', ['csrf' => 'x', 'kind' => 'tag', 'from' => 'a', 'to' => 'b'], $session))->status);
    }

    public function testPagesCanBeDraftsAndTheListShowsIt(): void
    {
        $session = $this->loggedIn();
        $post = ['csrf' => $this->csrf($session), 'title' => 'Noch nicht', 'slug' => 'bald', 'order' => '0', 'body' => 'x', 'draft' => '1'];

        $this->assertStringContainsString('name="draft"', $this->admin()->handle($this->req('GET', '/admin/pages/new', session: $session))->body);
        $this->admin()->handle($this->req('POST', '/admin/pages/save', $post, $session));

        $this->assertTrue($this->pages->get('bald')?->draft);
        $this->assertStringContainsString('Entwurf', $this->admin()->handle($this->req('GET', '/admin/pages', session: $session))->body);
        $this->assertStringContainsString('checked', preg_replace('#^.*?(<input[^>]*name="draft"[^>]*>).*$#s', '$1', $this->admin()->handle($this->req('GET', '/admin/pages/edit/bald', session: $session))->body));
    }

    public function testRestoringABackupNeedsCsrfConfirmationAndAZip(): void
    {
        $session = $this->loggedIn();
        $zip = $this->tmp . '/sicherung.zip';
        $archive = new \ZipArchive();
        $archive->open($zip, \ZipArchive::CREATE);
        $archive->addFromString('content/posts/zurueck/post.md', "---\ntitle: Zurück\ndate: 2026-01-01\n---\nText");
        $archive->close();
        $file = ['tmp_name' => $zip, 'name' => 'sicherung.zip'];
        $send = fn(array $post, array $files = ['backup' => null]) => $this->admin()->handle($this->req('POST', '/admin/restore', $post, $session, files: array_filter($files)));

        $this->assertSame(403, $send(['csrf' => 'x', 'confirm' => '1'], ['backup' => $file])->status);
        $this->assertSame(422, $send(['csrf' => $this->csrf($session)], ['backup' => $file])->status, 'ohne Bestätigung');
        $this->assertSame(422, $send(['csrf' => $this->csrf($session), 'confirm' => '1', 'backup_password' => self::PASSWORD])->status, 'ohne Datei');
        $this->assertSame(422, $send(['csrf' => $this->csrf($session), 'confirm' => '1', 'backup_password' => 'falsch'], ['backup' => $file])->status, 'falsches Passwort');
        $this->assertNull($this->posts->get('zurueck'));

        $res = $send(['csrf' => $this->csrf($session), 'confirm' => '1', 'backup_password' => self::PASSWORD], ['backup' => $file]);
        $this->assertSame('/admin/setup?restored=1', $res->headers['Location']);
        $this->assertSame('Zurück', new PostRepository($this->tmp . '/posts', new \DateTimeImmutable('@' . self::NOW))->get('zurueck')?->title, 'neu gelesen, der Cache der Testinstanz ist alt');
        $this->assertStringContainsString('name="backup"', $this->admin()->handle($this->req('GET', '/admin/setup', session: $session))->body);
        $this->assertStringContainsString('1 Datei', $this->admin()->handle($this->req('GET', '/admin/setup', session: $session, query: ['restored' => '1']))->body);
    }

    public function testModulesAreToldWhenAPostIsSavedOrDeleted(): void
    {
        $saved = [];
        $deleted = [];
        $hooks = new \Blocc\Core\Hooks();
        $hooks->on('post_saved', function (Post $p) use (&$saved): void {
            $saved[] = $p->slug;
        });
        $hooks->on('post_deleted', function (string $slug) use (&$deleted): void {
            $deleted[] = $slug;
        });
        $session = $this->loggedIn();
        $admin = $this->admin(hooks: $hooks);

        $admin->handle($this->req('POST', '/admin/save', ['csrf' => $this->csrf($session), 'title' => 'Neu', 'slug' => 'neu', 'date' => '2026-01-01T10:00', 'body' => 'x'], $session));
        $admin->handle($this->req('POST', '/admin/delete/neu', ['csrf' => $this->csrf($session)], $session));

        $this->assertSame(['neu'], $saved);
        $this->assertSame(['neu'], $deleted);
    }

    public function testMovingAPostTellsModulesAboutTheNewAndTheGoneAddress(): void
    {
        $this->blogPost('alt');
        $saved = [];
        $deleted = [];
        $hooks = new \Blocc\Core\Hooks();
        $hooks->on('post_saved', function (Post $p) use (&$saved): void {
            $saved[] = $p->slug;
        });
        $hooks->on('post_deleted', function (string $slug) use (&$deleted): void {
            $deleted[] = $slug;
        });
        $session = $this->loggedIn();

        $this->admin(hooks: $hooks)->handle($this->req('POST', '/admin/save', $this->editPost($this->csrf($session), ['slug' => 'neu']), $session));

        $this->assertSame(['neu'], $saved);
        $this->assertSame(['alt'], $deleted);
    }

    public function testRenamingAPostTellsModulesWhereItWentBeforeTheOldAddressIsGone(): void
    {
        $this->blogPost('alt');
        $log = [];
        $hooks = new Hooks();
        $hooks->on('post_moved', function (string $from, string $to) use (&$log): void {
            $log[] = "$from>$to";
        });
        $hooks->on('post_deleted', function (string $slug) use (&$log): void {
            $log[] = "-$slug";
        });
        $session = $this->loggedIn();

        $this->admin(hooks: $hooks)->handle($this->req('POST', '/admin/save', $this->editPost($this->csrf($session), ['slug' => 'neu']), $session));

        $this->assertSame(['alt>neu', '-alt'], $log);
    }

    public function testAModulePageNeedsLoginAndCsrfAndAppearsInTheMenu(): void
    {
        $hooks = new Hooks();
        $hooks->addPage('notizen', 'Notizen', 'puzzle', fn(Request $r, string $csrf): string|Response => $r->method === 'POST'
            ? new Response(302, '', ['Location' => '/admin/modules/notizen?saved=1']) : "<p>Inhalt $csrf</p>", fn(): int => 2);
        $admin = $this->admin(hooks: $hooks, modules: ['notizen' => ['state' => 'active', 'note' => '', 'time' => 0]]);
        $session = $this->loggedIn();

        $this->assertSame('/admin/login', $admin->handle($this->req('GET', '/admin/modules/notizen'))->headers['Location']);
        $page = $admin->handle($this->req('GET', '/admin/modules/notizen', session: $session));
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('<p>Inhalt ' . $this->csrf($session) . '</p>', $page->body);
        $this->assertMatchesRegularExpression('#<a href="/admin/modules/notizen" aria-current="page"[^>]*>.*?Notizen.*?2#s', $page->body);
        $this->assertDoesNotMatchRegularExpression('#<a href="/admin/modules" aria-current#', $page->body);
        $this->assertSame(403, $admin->handle($this->req('POST', '/admin/modules/notizen', [], $session))->status);
        $this->assertSame(302, $admin->handle($this->req('POST', '/admin/modules/notizen', ['csrf' => $this->csrf($session)], $session))->status);
        $this->assertSame(404, $admin->handle($this->req('GET', '/admin/modules/fehlt', session: $session))->status);
    }

    public function testTaxonomyPageUsesTheWordTagsLinksToThePublicPagesAndCountsPerRow(): void
    {
        $this->posts->save(new Post('a', 'A', new \DateTimeImmutable('2026-06-01 10:00'), null, ['PHP'], '', false, 'x', 'Küche'));
        $body = $this->admin()->handle($this->req('GET', '/admin/taxonomy', session: $this->loggedIn()))->body;

        $this->assertStringContainsString('Kategorien und Tags', $body);
        $this->assertStringNotContainsString('Schlagwörter', $body);
        $this->assertLink($body, '/kategorie/kueche', 'Ansehen');
        $this->assertLink($body, '/tag/php', 'Ansehen');
        $this->assertMatchesRegularExpression('#>\s*1 Beitrag\s*<#', $body);
    }

    public function testThePostFormOffersExistingTagsAsOneClickSuggestions(): void
    {
        $this->posts->save(new Post('a', 'A', new \DateTimeImmutable('2026-06-01 10:00'), null, ['PHP', 'Web'], '', false, 'x'));
        $this->posts->save(new Post('b', 'B', new \DateTimeImmutable('2026-06-02 10:00'), null, ['php'], '', false, 'x'));
        $body = $this->admin()->handle($this->req('GET', '/admin/new', session: $this->loggedIn()))->body;

        $this->assertSame(1, preg_match_all('#<button[^>]*data-tag="php"#i', $body), 'PHP und php sind ein Tag');
        $this->assertStringContainsString('data-tag="Web"', $body);
        $this->assertStringContainsString('x-data="tags"', $body);
    }

    // ---------- Erster Start und Update ----------

    private function freshCopy(): Session
    {
        foreach (glob($this->tmp . '/auth.json*') ?: [] as $file) {
            unlink($file);
        }
        $this->assertTrue($this->auth()->isDefault());
        $session = new Session();
        $this->assertStringContainsString('storage/auth/erster-login.txt', $this->admin()->handle($this->req('GET', '/admin/login', session: $session))->body);
        $res = $this->admin()->handle($this->req('POST', '/admin/login', ['csrf' => $this->csrf($session), 'user' => 'admin', 'password' => (string) file_get_contents($this->tmp . '/erster-login.txt')], $session));
        $this->assertSame('/admin', $res->headers['Location'] ?? '');

        return $session;
    }

    public function testAfterTheDefaultLoginAnOwnLoginMustBeSetFirst(): void
    {
        $session = $this->freshCopy();
        foreach (['/admin', '/admin/new', '/admin/settings', '/admin/code'] as $path) {
            $this->assertSame('/admin/start', $this->admin()->handle($this->req('GET', $path, session: $session))->headers['Location'] ?? '', $path);
        }
        $this->assertSame('/admin/start', $this->admin()->handle($this->req('POST', '/admin/save', ['csrf' => $this->csrf($session)], $session))->headers['Location'] ?? '');
        $this->assertStringContainsString('name="email"', $this->admin()->handle($this->req('GET', '/admin/start', session: $session))->body);

        $post = ['csrf' => $this->csrf($session), 'user' => 'alex', 'email' => 'alex@example.org', 'new' => 'password', 'confirm' => 'password'];
        $this->assertSame(422, $this->admin()->handle($this->req('POST', '/admin/start', $post, $session))->status);
        $this->assertSame(422, $this->admin()->handle($this->req('POST', '/admin/start', ['new' => self::PASSWORD] + $post, $session))->status, 'Wiederholung falsch');
        $good = ['new' => self::PASSWORD, 'confirm' => self::PASSWORD] + $post;
        $this->assertSame(403, $this->admin()->handle($this->req('POST', '/admin/start', ['csrf' => 'x'] + $good, $session))->status);
        $this->assertTrue($this->auth()->isDefault());

        $this->assertSame('/admin', $this->admin()->handle($this->req('POST', '/admin/start', $good, $session))->headers['Location'] ?? '');
        $this->assertFalse($this->auth()->isDefault());
        $this->assertSame(200, $this->admin()->handle($this->req('GET', '/admin', session: $session))->status);
    }

    public function testTheStartPageCannotReplaceAnExistingLogin(): void
    {
        $session = $this->loggedIn();
        $post = ['csrf' => $this->csrf($session), 'user' => 'sam', 'email' => 'sam@example.org', 'new' => 'ein-neues-passwort-456', 'confirm' => 'ein-neues-passwort-456'];

        $this->assertSame('/admin', $this->admin()->handle($this->req('POST', '/admin/start', $post, $session))->headers['Location'] ?? '');
        $this->assertSame('alex', $this->auth()->identity()['user']);
    }

    public function testUpdateNeedsCsrfPasswordAndAValidZip(): void
    {
        $session = $this->loggedIn();
        file_put_contents($this->tmp . '/x.zip', 'kein zip');
        $files = ['update' => ['tmp_name' => $this->tmp . '/x.zip', 'name' => 'blocc2_update.zip']];
        $send = fn(array $post, array $files) => $this->admin()->handle($this->req('POST', '/admin/update', $post + ['csrf' => $this->csrf($session)], $session, files: $files));

        $this->assertSame(403, $send(['csrf' => 'x'], $files)->status);
        $this->assertStringContainsString('Das Passwort stimmt nicht.', $send(['password' => 'falsch-falsch-123'], $files)->body);
        $this->assertStringContainsString('blocc2_update.zip auswählen', $send(['password' => self::PASSWORD], [])->body);
        $this->assertStringContainsString('keine gültige ZIP-Datei', $send(['password' => self::PASSWORD], $files)->body);
        $this->assertStringContainsString('action="/admin/update"', $this->admin()->handle($this->req('GET', '/admin/setup', session: $session))->body);
    }

    public function testForgottenPasswordCanBeResetFromTheLoginPage(): void
    {
        $session = new Session();
        $get = fn(string $path, array $query = []) => $this->admin()->handle($this->req('GET', $path, session: $session, query: $query));
        $send = fn(string $path, array $post) => $this->admin()->handle($this->req('POST', $path, $post + ['csrf' => $this->csrf($session)], $session));
        $this->assertLink($get('/admin/login')->body, '/admin/forgot', 'Passwort vergessen?');
        $this->assertSame(200, $get('/admin/forgot')->status);
        $this->assertSame(403, $send('/admin/forgot', ['csrf' => 'x', 'user' => 'alex'])->status);

        $this->assertSame('/admin/reset', $send('/admin/forgot', ['user' => 'sam'])->headers['Location'] ?? '');
        $this->assertSame([], $this->later);
        $this->assertSame('/admin/reset', $send('/admin/forgot', ['user' => 'alex'])->headers['Location'] ?? '', 'gleiche Antwort, ob es den Namen gibt oder nicht');
        $this->assertSame([], $this->mails, 'die Mail geht erst nach der Antwort raus, sonst verriete die Dauer den Namen');
        array_map(fn(\Closure $do) => $do(), $this->later);
        $this->assertSame('alex@example.org', $this->mails[0][0]);
        $this->assertStringNotContainsString('alex@example.org', $get('/admin/reset')->body, 'verrät die Adresse nicht');

        preg_match('/^[A-Z2-7]{4}-[A-Z2-7]{4}-[A-Z2-7]{4}$/m', $this->mails[0][2], $m);
        $good = ['code' => $m[0], 'new' => 'ein-neues-passwort-456', 'confirm' => 'ein-neues-passwort-456'];
        $this->assertSame(422, $send('/admin/reset', ['confirm' => 'anders'] + $good)->status);
        $this->assertSame(422, $send('/admin/reset', ['code' => 'AAAA-AAAA-AAAA'] + $good)->status);
        $this->assertSame('/admin/login?reset=1', $send('/admin/reset', $good)->headers['Location'] ?? '');
        $this->assertStringContainsString('Das neue Passwort gilt', $get('/admin/login', ['reset' => '1'])->body);
        $this->assertArrayNotHasKey('admin', $session->data, 'kein automatischer Login, sonst fiele der zweite Faktor weg');
    }

    public function testTheMailboxIsOnlySavedAfterPasswordCodeAndAWorkingTestMail(): void
    {
        $settings = new \Blocc\Models\MailSettings($this->tmp . '/mail.json');
        $session = $this->loggedIn();
        $post = ['csrf' => $this->csrf($session), 'host' => 'smtp.example.org', 'port' => '587', 'user' => 'blog@example.org', 'password' => 'postfach-geheim', 'from' => '', 'current' => self::PASSWORD, 'code' => Totp::code($this->secret, self::NOW)];
        $send = fn(array $change = []) => $this->admin()->handle($this->req('POST', '/admin/mail', $change + $post, $session));

        $this->assertSame('/admin/login', $this->admin()->handle($this->req('GET', '/admin/mail'))->headers['Location'] ?? '');
        $this->assertSame(403, $send(['csrf' => 'x'])->status);
        $this->assertSame(422, $send(['host' => ''])->status);
        $this->assertSame(422, $send(['current' => 'falsch-falsch-123'])->status);
        $this->assertSame(422, $send(['code' => ''])->status, 'mit Zwei-Faktor auch der Code');
        $this->assertSame([], $this->mails);

        $this->mailWorks = false;
        $failed = $send();
        $this->assertSame(502, $failed->status);
        $this->assertStringContainsString('Anmeldung am Server gescheitert', $failed->body);
        $this->assertStringNotContainsString('postfach-geheim', $failed->body);
        $this->assertNull($settings->get());

        $this->mailWorks = true;
        $ok = $send(['code' => Totp::code($this->secret, self::NOW + 30)]);
        $this->assertSame('/admin/mail?saved=1', $ok->headers['Location'] ?? '');
        $this->assertSame(['alex@example.org', 'smtp.example.org'], [$this->mails[1][0], $this->mails[1][3]]);
        $this->assertSame('smtp.example.org', $settings->get()['host'] ?? '');
        $page = $this->admin()->handle($this->req('GET', '/admin/mail', session: $session))->body;
        $this->assertStringContainsString('value="smtp.example.org"', $page);
        $this->assertStringNotContainsString('postfach-geheim', $page);
        $this->assertLink($this->admin()->handle($this->req('GET', '/admin/setup', session: $session))->body, '/admin/mail', 'Mailversand ändern');
    }

    public function testTheMailboxCanBeSwitchedOffAgain(): void
    {
        $this->auth()->setup('alex', 'alex@example.org', self::PASSWORD);
        $settings = new \Blocc\Models\MailSettings($this->tmp . '/mail.json');
        $settings->save(['host' => 'smtp.example.org', 'port' => 587, 'user' => 'a@example.org', 'password' => 'b', 'from' => 'a@example.org']);
        $session = $this->loggedIn();

        $res = $this->admin()->handle($this->req('POST', '/admin/mail', ['csrf' => $this->csrf($session), 'off' => '1', 'current' => self::PASSWORD], $session));

        $this->assertSame('/admin/mail?saved=1', $res->headers['Location'] ?? '');
        $this->assertNull($settings->get());
    }

    public function testSettingsAndSetupAreSeparatePages(): void
    {
        $session = $this->loggedIn();
        $settings = $this->admin()->handle($this->req('GET', '/admin/settings', session: $session))->body;
        $setup = $this->admin()->handle($this->req('GET', '/admin/setup', session: $session))->body;

        $this->assertLink($settings, '/admin/setup', 'Setup');
        foreach (['href="/admin/export"', 'action="/admin/restore"', 'action="/admin/update"', 'href="/admin/mail"', 'href="/admin/password"', 'href="/admin/totp"'] as $technical) {
            $this->assertStringNotContainsString($technical, $settings);
            $this->assertStringContainsString($technical, $setup);
        }
        $this->assertStringNotContainsString('action="/admin/settings"', $setup);
    }

    public function testTheDevelopmentFolderHasTheUploadFieldTooButOnlyChecksThePackage(): void
    {
        mkdir($this->tmp . '/tests');
        $session = $this->loggedIn();
        $page = $this->admin()->handle($this->req('GET', '/admin/setup', session: $session))->body;
        $this->assertStringContainsString('name="update"', $page);
        $this->assertStringNotContainsString('id="password"', $page);

        $zip = new \ZipArchive();
        $zip->open($this->tmp . '/up.zip', \ZipArchive::CREATE);
        $files = ['version.json' => '{"version":"9.0.0","php":"8.5.0"}', 'app/Core/Kernel.php' => 'neu', 'app/Views/admin/a.latte' => 'neu', 'vendor/autoload.php' => 'neu', 'themes/classic/a.latte' => 'neu', 'public/index.php' => 'neu'];
        foreach ($files + ['signature.txt' => TestKey::sign($files)] as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $res = $this->admin()->handle($this->req('POST', '/admin/update', ['csrf' => $this->csrf($session)], $session, files: ['update' => ['tmp_name' => $this->tmp . '/up.zip', 'name' => 'blocc2_update.zip']]));

        $this->assertSame('/admin/setup?checked=1', $res->headers['Location'] ?? '');
        $this->assertFileDoesNotExist($this->tmp . '/app/Core/Kernel.php');
        $this->assertStringContainsString('Das Paket ist in Ordnung', $this->admin()->handle($this->req('GET', '/admin/setup', session: $session, query: ['checked' => '1']))->body);
    }

    public function testUploadsTheServerCutOffAreReportedInsteadOfIgnored(): void
    {
        $session = $this->loggedIn();
        $cut = ['tmp_name' => '', 'name' => 'gross.png'];
        $send = fn(string $path, array $post, string $field) => $this->admin()->handle($this->req('POST', $path, $post + ['csrf' => $this->csrf($session)], $session, files: [$field => $cut]));

        $res = $send('/admin/save', ['title' => 'Mit Bild', 'date' => '2026-07-01T10:00', 'image_alt' => 'Meer', 'body' => 'Mein langer Text'], 'image_file');
        $this->assertSame(422, $res->status);
        $this->assertStringContainsString('kam nicht vollständig an', $res->body);
        $this->assertStringContainsString('Mein langer Text', $res->body);
        $this->assertFalse($this->posts->exists('mit-bild'));
        foreach ([['/admin/media/upload', [], 'file'], ['/admin/restore', ['confirm' => '1', 'backup_password' => self::PASSWORD], 'backup'], ['/admin/update', ['password' => self::PASSWORD], 'update']] as [$path, $post, $field]) {
            $this->assertStringContainsString('kam nicht vollständig an', $send($path, $post, $field)->body, $path);
        }
    }

    public function testARequestAboveThePostLimitGetsAClearAnswer(): void
    {
        $res = $this->admin()->handle(new Request('POST', '/admin/restore', [], '1.1.1.1', self::NOW, $this->loggedIn(), cut: true));
        $this->assertSame(413, $res->status);
        $this->assertStringContainsString('kam nicht vollständig an', $res->body);
    }

    public function testTheOwnerGetsAMailWhenPasswordOrSecondFactorChange(): void
    {
        $session = $this->loggedIn();
        $post = ['csrf' => $this->csrf($session), 'password' => self::PASSWORD, 'code' => Totp::code($this->secret, self::NOW)];
        $this->assertSame('/admin/totp?saved=1', $this->admin()->handle($this->req('POST', '/admin/totp', $post, $session))->headers['Location'] ?? '');
        $this->assertStringContainsString('ausgeschaltet', $this->mails[0][2] ?? '');

        $this->mails = [];
        $code = $this->auth()->requestReset('alex', '1.1.1.1', self::NOW);
        $this->admin()->handle($this->req('POST', '/admin/reset', ['csrf' => $this->csrf($session), 'code' => (string) $code, 'new' => 'ein-neues-passwort-456', 'confirm' => 'ein-neues-passwort-456'], $session));
        $this->assertStringContainsString('neues Passwort festgelegt', $this->mails[0][2] ?? '');
        $this->assertStringNotContainsString('ein-neues-passwort-456', $this->mails[0][2] ?? '');
    }

    public function testSetupNamesFoldersWithoutWritePermission(): void
    {
        $session = $this->loggedIn();
        mkdir($this->tmp . '/themes');
        chmod($this->tmp . '/themes', 0o555);
        $body = $this->admin()->handle($this->req('GET', '/admin/setup', session: $session))->body;
        chmod($this->tmp . '/themes', 0o755);
        $this->assertStringContainsString('Schreibrechte fehlen', $body);
        $this->assertStringContainsString('<code>themes</code>', $body);
    }

    /** @return iterable<string, array{string, string}> */
    public static function routes(): iterable
    {
        foreach (AdminController::ROUTES as $path => $methods) {
            foreach (array_keys($methods) as $method) {
                yield "$method $path" => [$method, str_replace('*', 'hallo', $path)];
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routes')]
    public function testEveryPostRouteNeedsACsrfToken(string $method, string $path): void
    {
        $status = $this->admin()->handle($this->req($method, $path, [], $this->loggedIn()))->status;

        $method === 'POST' ? $this->assertSame(403, $status) : $this->assertNotSame(403, $status);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routes')]
    public function testEveryRouteExceptTheLoginPagesNeedsALogin(string $method, string $path): void
    {
        $session = new Session();
        $res = $this->admin()->handle($this->req($method, $path, ['csrf' => $this->csrf($session)], $session));

        $open = in_array($path, ['/admin/login', '/admin/forgot', '/admin/reset'], true);
        $this->assertSame(!$open, str_starts_with($res->headers['Location'] ?? '', '/admin/login'));
    }

    public function testAnExpiredSessionSaysThatNothingWasSaved(): void
    {
        $res = $this->admin()->handle($this->req('POST', '/admin/save', ['title' => 'x']));
        $this->assertSame('/admin/login?expired=1', $res->headers['Location']);
        $this->assertStringContainsString('nichts gespeichert', $this->admin()->handle($this->req('GET', '/admin/login', query: ['expired' => '1']))->body);

        $this->assertSame('/admin/login', $this->admin()->handle($this->req('POST', '/admin/logout'))->headers['Location'], 'Abmelden braucht keinen Hinweis');
    }

    public function testLoggedInVisitorsSkipTheLoginForm(): void
    {
        $this->assertSame('/admin', $this->admin()->handle($this->req('GET', '/admin/login', session: $this->loggedIn()))->headers['Location'] ?? '');
    }

    public function testOnlyPublicPostsAndPagesLinkToTheirPublicAddress(): void
    {
        $this->blogPost('live');
        $this->posts->save($this->posts->get('live')?->with(slug: 'bald', date: new \DateTimeImmutable('@' . (self::NOW + 86400))));
        $this->pages->save(new Page('offen', 'Offen', 'x', false, false, 0));
        $this->pages->save(new Page('skizze', 'Skizze', 'x', false, false, 0, true));
        $get = fn(string $path): string => $this->admin()->handle($this->req('GET', $path, session: $this->loggedIn(), query: ['saved' => '1']))->body;

        $this->assertStringContainsString('href="/blog/live"', $get('/admin/edit/live'));
        $this->assertStringNotContainsString('href="/blog/bald"', $get('/admin/edit/bald'));
        $this->assertStringContainsString('href="/offen"', $get('/admin/pages/edit/offen'));
        $this->assertStringNotContainsString('href="/skizze"', $get('/admin/pages/edit/skizze'));
        $this->assertStringContainsString('href="/offen"', $get('/admin/pages'));
        $this->assertStringNotContainsString('href="/skizze"', $get('/admin/pages'));
    }

    public function testDeletingAndUploadingAreConfirmed(): void
    {
        foreach (['/admin' => 'Beitrag gelöscht', '/admin/pages' => 'Seite gelöscht', '/admin/media' => 'Bild gelöscht'] as $path => $text) {
            $this->assertStringContainsString($text, $this->admin()->handle($this->req('GET', $path, session: $this->loggedIn(), query: ['deleted' => '1']))->body);
        }
        $this->assertStringContainsString('Bild hochgeladen', $this->admin()->handle($this->req('GET', '/admin/media', session: $this->loggedIn(), query: ['saved' => '1']))->body);
    }

    public function testEveryPasswordFieldCanBeRevealed(): void
    {
        foreach (['/admin/password' => 3, '/admin/identity' => 1, '/admin/totp' => 1, '/admin/mail' => 2, '/admin/setup' => 2, '/admin/settings' => 1, '/admin/code' => 1] as $path => $count) {
            $body = $this->admin()->handle($this->req('GET', $path, session: $this->loggedIn()))->body;
            $this->assertSame($count, substr_count($body, 'type="password"'), $path);
            $this->assertSame($count, substr_count($body, 'x-data="reveal"'), $path);
        }
    }

    public function testRejectedFormsCountAsUnsaved(): void
    {
        $session = $this->loggedIn();
        $body = $this->admin()->handle($this->req('POST', '/admin/save', ['csrf' => $this->csrf($session), 'title' => ''], $session))->body;

        $this->assertStringContainsString('data-unsaved', $body);
        $this->assertStringNotContainsString('data-unsaved', $this->admin()->handle($this->req('GET', '/admin/new', session: $session))->body);
    }

    public function testPagesRejectABadSlugABadOrderAndAMissingPage(): void
    {
        $session = $this->loggedIn();
        $save = fn(array $post): Response => $this->admin()->handle($this->req('POST', '/admin/pages/save', $post + ['csrf' => $this->csrf($session), 'title' => 'T', 'slug' => 'gut', 'body' => 'x', 'order' => '0'], $session));

        $this->assertStringContainsString('URL-Slug ungültig', $save(['slug' => '../böse'])->body);
        $this->assertStringContainsString('ganze Zahl', $save(['order' => 'eins'])->body);
        $this->assertSame(404, $save(['edit' => '1', 'slug' => 'gibt-es-nicht'])->status);
        $this->assertSame([], $this->pages->all());
    }

    public function testAPostCannotUseAnImageThatIsGone(): void
    {
        $session = $this->loggedIn();
        $res = $this->admin()->handle($this->req('POST', '/admin/save', ['csrf' => $this->csrf($session), 'title' => 'T', 'slug' => 't', 'date' => '2026-06-02T10:00', 'body' => 'x', 'image' => 'weg-12345678', 'image_alt' => 'Alt'], $session));

        $this->assertSame(422, $res->status);
        $this->assertStringContainsString('gibt es nicht mehr', $res->body);
        $this->assertFalse($this->posts->exists('t'));
    }

    public function testATagCannotBeRenamedToSomethingWithACommaOrAnEndlessName(): void
    {
        $this->blogPost('a');
        $session = $this->loggedIn();
        foreach (['eins, zwei', str_repeat('x', 81)] as $to) {
            $this->assertSame(422, $this->admin()->handle($this->req('POST', '/admin/taxonomy/rename', ['csrf' => $this->csrf($session), 'kind' => 'tag', 'from' => 'php', 'to' => $to], $session))->status);
        }
        $this->assertSame(['php'], $this->posts->find('a')?->tags);
    }

    public function testBackupProblemsAreShownInTheSetup(): void
    {
        $this->blogPost('a');
        $session = $this->loggedIn();
        file_put_contents($this->tmp . '/kaputt.zip', 'kein zip');
        $res = $this->admin()->handle($this->req('POST', '/admin/restore', ['csrf' => $this->csrf($session), 'confirm' => '1', 'backup_password' => self::PASSWORD], $session, files: ['backup' => ['tmp_name' => $this->tmp . '/kaputt.zip', 'name' => 'b.zip']]));
        $this->assertSame(422, $res->status);
        $this->assertStringContainsString('keine gültige ZIP-Datei', $res->body);

        chmod($this->tmp . '/posts/a/post.md', 0o000);
        $res = $this->admin()->handle($this->req('POST', '/admin/export', ['csrf' => $this->csrf($session), 'password' => self::PASSWORD, 'code' => Totp::code($this->secret, self::NOW)], $session));
        chmod($this->tmp . '/posts/a/post.md', 0o644);
        $this->assertSame(500, $res->status);
        $this->assertStringContainsString('nicht lesbar', $res->body);
    }

    public function testWithoutMailboxAndUpdaterTheirFormsDoNotExist(): void
    {
        $session = $this->loggedIn();
        foreach (['/admin/mail', '/admin/update'] as $path) {
            $this->assertSame(404, $this->admin(tools: false)->handle($this->req('POST', $path, ['csrf' => $this->csrf($session)], $session))->status, $path);
        }
    }

    public function testModulesAppearInTheMenuOnlyWhenThereAreSome(): void
    {
        $state = fn(string $state, string $note = ''): array => ['state' => $state, 'note' => $note, 'time' => 1_700_000_000];
        $get = fn(array $modules, string $path): Response => $this->admin(modules: $modules)->handle($this->req('GET', $path, session: $this->loggedIn()));

        $this->assertStringNotContainsString('href="/admin/modules"', $get([], '/admin')->body);
        $this->assertStringContainsString('Noch keine Module', $get([], '/admin/modules')->body);

        $this->assertStringContainsString('href="/admin/modules"', $get(['lesezeichen' => $state('inactive')], '/admin')->body);
        $body = $get(['lesezeichen' => $state('active'), 'kaputt' => $state('error', 'syntax error <x>'), 'pause' => $state('inactive'), '123' => $state('active'), 'stolpert' => $state('failed', 'boom <y>')], '/admin/modules')->body;
        $this->assertMatchesRegularExpression('#href="/admin/modules" aria-current="page"#', $body);
        $this->assertMatchesRegularExpression('#Lesezeichen</td>\s*<td>\s*Aktiv#', $body);
        $this->assertStringContainsString('syntax error &lt;x&gt;', $body);
        $this->assertMatchesRegularExpression('#Pause</td>\s*<td>\s*<span[^>]*>Inaktiv</span>#', $body);
        $this->assertMatchesRegularExpression('#Stolpert</td>\s*<td>\s*Aktiv <span.*?Fehler</span> <time[^>]*>1[45].11.2023, \d\d:\d\d</time>: boom &lt;y&gt;#s', $body);
        $this->assertSame(2, substr_count($body, 'Fehler</span>'));
    }

    public function testABrokenModulePageKeepsTheDashboardAndNamesTheModule(): void
    {
        $hooks = new Hooks();
        $hooks->addPage('notizen', 'Notizen', 'puzzle', fn(): string => throw new \RuntimeException('kaputt <x>'));
        $log = ini_set('error_log', '/dev/null');
        $page = $this->admin(hooks: $hooks, modules: ['notizen' => ['state' => 'active', 'note' => '', 'time' => 0]])->handle($this->req('GET', '/admin/modules/notizen', session: $this->loggedIn()));
        ini_set('error_log', (string) $log);

        $this->assertSame(500, $page->status);
        $this->assertStringContainsString('href="/admin/modules"', $page->body);
        $this->assertStringContainsString('Fehler im Modul „Notizen“: kaputt &lt;x&gt;', $page->body);
    }
}
