<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Controllers\BlogController;
use Blocc\Models\Media;
use Blocc\Models\PageRepository;
use Blocc\Models\PostRepository;
use Blocc\Views\Markdown;
use PHPUnit\Framework\TestCase;

final class AppTest extends TestCase
{
    use LinkAssertions;

    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/blocc2-app-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/posts', 0o777, true);
    }

    protected function tearDown(): void
    {
        $rm = static function (string $d) use (&$rm): void {
            foreach (glob("$d/{,.}*", GLOB_BRACE) ?: [] as $f) {
                if (in_array(basename($f), ['.', '..'], true)) {
                    continue;
                }
                is_dir($f) ? $rm($f) : unlink($f);
            }
            rmdir($d);
        };
        $rm($this->tmp);
    }

    private function post(string $slug, string $front, string $body = 'Text'): void
    {
        mkdir("$this->tmp/posts/$slug");
        file_put_contents("$this->tmp/posts/$slug/post.md", "---\n$front\n---\n$body");
    }

    /** @param array<string, mixed> $site */
    private function app(int $perPage = 10, array $site = [], ?\Blocc\Core\Hooks $hooks = null, ?\Blocc\Models\CustomCode $custom = null): BlogController
    {
        $latte = \Blocc\Views\Templates::engine(__DIR__ . '/../themes/classic', $this->tmp . '/latte', autoRefresh: true);

        return new BlogController(
            new PostRepository($this->tmp . '/posts', new \DateTimeImmutable('2026-12-21 12:00')),
            new PageRepository($this->tmp . '/static'),
            new Media($this->tmp . '/uploads'),
            new Markdown('example.org'),
            $latte,
            $site + [
                'title' => 'Kopfsalat', 'tagline' => 'Ein Blog', 'url' => 'https://example.org', 'lang' => 'de', 'per_page' => $perPage,
                'theme' => 'system', 'accent' => '#075985', 'accent_dark' => '#7dd3fc', 'footer_text' => '', 'contact_email' => '', 'author' => '', 'bio' => '', 'avatar' => '', 'logo' => '', 'logo_dark' => '', 'website' => '', 'github' => '', 'linkedin' => '', 'x' => '', 'youtube' => '', 'instagram' => '', 'discord' => '', 'toc_min' => 3, 'related_count' => 3, 'reading_time' => true, 'sidebar' => 'right', 'reading_width' => 70, 'font_size' => 18, 'body_font' => 'serif', 'show_search' => true,
            ],
            hooks: $hooks ?? new \Blocc\Core\Hooks(),
            custom: $custom,
        );
    }

    /** Nur der Hauptbereich: Die Sidebar listet auf jeder Seite auch andere Beiträge. */
    private function main(string $html): string
    {
        preg_match('#<main.*?</main>#s', $html, $m);

        return $m[0] ?? '';
    }

    // ---------- Darstellung aus den Einstellungen ----------

    public function testLayoutLoadsTheThemeScriptFromTheHead(): void
    {
        $head = explode('</head>', $this->app()->handle('GET', '/')->body)[0];

        $this->assertMatchesRegularExpression('#<script src="/assets/theme\.js\?v=[0-9a-f]{8}"></script>#', $head, 'Skript im Kopf, damit die Wahl vor dem ersten Zeichnen gilt');
    }

    public function testSystemThemeSetsNoAttributeOnTheHtmlElement(): void
    {
        $this->assertMatchesRegularExpression('/<html lang="de"(?![^>]*data-theme)/', $this->app()->handle('GET', '/')->body);
    }

    public function testForcedThemeIsRenderedOnTheHtmlElement(): void
    {
        $this->assertStringContainsString('<html lang="de" data-theme="dark"', $this->app(site: ['theme' => 'dark'])->handle('GET', '/')->body);
        $this->assertStringContainsString('data-theme="light"', $this->app(site: ['theme' => 'light'])->handle('GET', '/')->body);
    }

    public function testAccentColorsComeFromTheSettings(): void
    {
        $res = $this->app(site: ['accent' => '#9d174d', 'accent_dark' => '#f9a8d4'])->handle('GET', '/');

        $this->assertStringContainsString('style="--accent:#9d174d;--accent-dark:#f9a8d4;', $res->body);
    }

    public function testThemeSwitchIsOneButtonThatStartsHiddenWithoutScript(): void
    {
        $body = $this->app()->handle('GET', '/')->body;

        $this->assertSame(1, preg_match_all('#<button type="button"[^>]*data-theme-toggle[^>]*>.*?</button>#s', $body, $m));
        $this->assertMatchesRegularExpression('#^<button[^>]*\shidden[\s>]#', $m[0][0]);
        $this->assertStringContainsString('aria-label="Farbschema wechseln"', $m[0][0]);
        foreach (['light', 'dark', 'system'] as $value) {
            $this->assertStringContainsString('data-theme-icon="' . $value . '"', $m[0][0]);
        }
    }

    public function testFooterShowsTheFooterTextEscaped(): void
    {
        $body = $this->app(site: ['footer_text' => '<b>Hallo</b> & Tschüss'])->handle('GET', '/')->body;

        $this->assertStringContainsString('&lt;b&gt;Hallo&lt;/b&gt; &amp; Tschüss', $body);
        $this->assertStringNotContainsString('<b>Hallo</b>', $body);
    }

    public function testContactLinkAppearsOnlyWithAnEmail(): void
    {
        $this->assertLink($this->app(site: ['contact_email' => 'kontakt@example.org'])->handle('GET', '/')->body, 'mailto:kontakt@example.org', 'Kontakt');
        $this->assertStringNotContainsString('mailto:', $this->app()->handle('GET', '/')->body);
    }

    public function testLongUnbreakableWordsCannotBurstTheColumn(): void
    {
        $this->post('lang', "title: Lang\ndate: 2026-12-01", 'Ein `' . str_repeat('a', 200) . '` im Text.');

        $this->assertMatchesRegularExpression('/<div class="entry\b/', $this->app()->handle('GET', '/blog/lang')->body);
        $this->assertMatchesRegularExpression('/\.entry\{[^}]*overflow-wrap:anywhere/', (string) file_get_contents(__DIR__ . '/../public/assets/classic.css'), 'Regel .entry bricht lange Wörter um');
    }

    public function testHomeListsPostsWithLinksAndCanonical(): void
    {
        $this->post('hallo', "title: Hallo Welt\ndate: 2026-12-01");
        $res = $this->app()->handle('GET', '/');

        $this->assertSame(200, $res->status);
        $this->assertLink($res->body, '/blog/hallo', 'Hallo Welt');
        $this->assertStringContainsString('<link rel="canonical" href="https://example.org/">', $res->body);
        $this->assertStringContainsString('<html lang="de"', $res->body);
    }

    public function testTitlesAreEscaped(): void
    {
        $this->post('x', "title: \"<script>alert(1)</script>\"\ndate: 2026-12-01");
        $body = $this->app()->handle('GET', '/')->body;

        $this->assertStringNotContainsString('<script>alert', $body);
        $this->assertStringContainsString('&lt;script&gt;', $body);
    }

    public function testPostPage(): void
    {
        $this->post('hallo', "title: Hallo Welt\ndate: 2026-12-21\nsummary: Kurz.", 'Das ist **fett**.');
        $res = $this->app()->handle('GET', '/blog/hallo');

        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('<title>Hallo Welt – Kopfsalat</title>', $res->body);
        $this->assertStringContainsString('<strong>fett</strong>', $res->body);
        $this->assertStringContainsString('<time datetime="2026-12-21">21.12.2026</time>', $res->body);
        $this->assertStringContainsString('<meta name="description" content="Kurz.">', $res->body);
        $this->assertStringContainsString('<link rel="canonical" href="https://example.org/blog/hallo">', $res->body);
    }

    public function testUnknownAndDraftPostsAre404(): void
    {
        $this->post('entwurf', "title: E\ndate: 2026-01-01\ndraft: true");

        $this->assertSame(404, $this->app()->handle('GET', '/blog/entwurf')->status);
        $this->assertSame(404, $this->app()->handle('GET', '/blog/gibt-es-nicht')->status);
        $this->assertSame(404, $this->app()->handle('GET', '/a/b/c')->status);
    }

    public function testEveryPageHasOneH1MainLandmarkAndSkipLink(): void
    {
        $this->post('a', "title: A\ndate: 2026-12-01\ntags: [php]");
        $app = $this->app();

        foreach (['/', '/blog/a', '/tag/php', '/archiv', '/blog/nope'] as $path) {
            $body = $app->handle('GET', $path)->body;
            $this->assertSame(1, substr_count($body, '<h1'), "$path: genau ein h1");
            $this->assertStringContainsString('<main id="main"', $body, $path);
            $this->assertStringContainsString('class="skip ', $body, $path);
        }
    }

    public function testTagPage(): void
    {
        $this->post('a', "title: Mit Tag\ndate: 2026-12-01\ntags: [php]");
        $this->post('b', "title: Ohne Tag\ndate: 2026-12-02");
        $app = $this->app();

        $body = $this->main($app->handle('GET', '/tag/php')->body);
        $this->assertStringContainsString('Mit Tag', $body);
        $this->assertStringNotContainsString('Ohne Tag', $body);
        $this->assertSame(404, $app->handle('GET', '/tag/leer')->status);
    }

    public function testTagPageShowsTheTagAsWritten(): void
    {
        $this->post('a', "title: A\ndate: 2026-12-01\ntags: [PHP, Küche]");
        $body = $this->app()->handle('GET', '/tag/kueche')->body;

        $this->assertStringContainsString('Beiträge mit dem Tag „Küche“', $body);
        $this->assertStringContainsString('<title>Tag: Küche – Kopfsalat</title>', $body);
    }

    public function testPagination(): void
    {
        $this->post('a', "title: Eins\ndate: 2026-12-03");
        $this->post('b', "title: Zwei\ndate: 2026-12-02");
        $this->post('c', "title: Drei\ndate: 2026-12-01");
        $app = $this->app(perPage: 2);

        $home = $this->main($app->handle('GET', '/')->body);
        $this->assertStringContainsString('Eins', $home);
        $this->assertStringContainsString('Zwei', $home);
        $this->assertStringNotContainsString('Drei', $home);
        $this->assertStringContainsString('<a href="/seite/2" rel="next"', $home);

        $page2 = $app->handle('GET', '/seite/2');
        $this->assertStringContainsString('Drei', $this->main($page2->body));
        $this->assertStringContainsString('<a href="/" rel="prev"', $page2->body);
        $this->assertSame(404, $app->handle('GET', '/seite/3')->status);

        $one = $app->handle('GET', '/seite/1');
        $this->assertSame(301, $one->status);
        $this->assertSame('/', $one->headers['Location']);
    }

    public function testLegacyShortUrlRedirects(): void
    {
        $this->post('hallo', "title: H\ndate: 2026-12-01");
        $app = $this->app();

        $res = $app->handle('GET', '/hallo');
        $this->assertSame(301, $res->status);
        $this->assertSame('/blog/hallo', $res->headers['Location']);
        $this->assertSame(404, $app->handle('GET', '/unbekannt')->status);
    }

    public function testArchiveListsAllPostsByYear(): void
    {
        $this->post('a', "title: Neu\ndate: 2026-12-01");
        $this->post('b', "title: Alt\ndate: 2025-01-01");
        $body = $this->main($this->app()->handle('GET', '/archiv')->body);

        $this->assertStringContainsString('<h2 id="2026"', $body);
        $this->assertStringContainsString('<h2 id="2025"', $body);
        $this->assertLessThan(strpos($body, 'Alt'), strpos($body, 'Neu'));
    }

    public function testOnlyGetAndHeadAreAllowed(): void
    {
        $app = $this->app();

        $res = $app->handle('POST', '/');
        $this->assertSame(405, $res->status);
        $this->assertSame('GET, HEAD', $res->headers['Allow']);
    }

    public function testHeadHasNoBodyButSameStatus(): void
    {
        $this->post('a', "title: A\ndate: 2026-12-01");
        $res = $this->app()->handle('HEAD', '/');

        $this->assertSame(200, $res->status);
        $this->assertSame('', $res->body);
    }

    public function testHtmlContentType(): void
    {
        $this->assertSame('text/html; charset=utf-8', $this->app()->handle('GET', '/')->headers['Content-Type']);
    }

    public function testAtomFeedIsWellFormedWithFullContent(): void
    {
        $this->post('a', "title: \"Tom & Jerry\"\ndate: 2026-12-01 10:00", 'Das ist **fett**.');
        $res = $this->app()->handle('GET', '/feed');

        $this->assertSame(200, $res->status);
        $this->assertSame('application/atom+xml; charset=utf-8', $res->headers['Content-Type']);
        $xml = simplexml_load_string($res->body);
        $this->assertNotFalse($xml, 'Feed muss wohlgeformtes XML sein');
        $xml->registerXPathNamespace('a', 'http://www.w3.org/2005/Atom');
        $this->assertSame('Tom & Jerry', (string) $xml->xpath('//a:entry/a:title')[0]);
        $this->assertSame('https://example.org/blog/a', (string) $xml->xpath('//a:entry/a:link/@href')[0]);
        $this->assertStringContainsString('<strong>fett</strong>', (string) $xml->xpath('//a:entry/a:content')[0]);
        $this->assertMatchesRegularExpression('/^2026-12-01T10:00:00[+-]\d\d:\d\d$/', (string) $xml->xpath('//a:entry/a:updated')[0]);
    }

    public function testFeedDateIsTheLatestChangeOfAnyPost(): void
    {
        $this->post('neu', "title: Neu\ndate: 2026-12-01");
        $this->post('alt', "title: Alt\ndate: 2026-01-01\nupdated: 2026-12-20");
        $xml = simplexml_load_string($this->app(site: ['lang' => 'en'])->handle('GET', '/feed')->body);

        $this->assertStringStartsWith('2026-12-20', (string) $xml->updated);
        $this->assertSame('en', (string) $xml->attributes('xml', true)['lang']);
    }

    public function testFeedUsesAbsoluteAddressesForImagesAndLinks(): void
    {
        $this->post('a', "title: A\ndate: 2026-12-01", "![Bild](/uploads/x-480.webp) [Archiv](/archiv)\n\n`src=\"/x\"`");
        $xml = simplexml_load_string($this->app()->handle('GET', '/feed')->body);
        $html = (string) $xml->entry[0]->content;

        $this->assertStringContainsString('src="https://example.org/uploads/x-480.webp"', $html);
        $this->assertStringContainsString('href="https://example.org/archiv"', $html);
        $this->assertStringContainsString('src=&quot;/x&quot;', $html, 'Codebeispiele bleiben unverändert');
    }

    public function testFeedSurvivesControlCharactersAndEmptyBlog(): void
    {
        $this->assertNotFalse(simplexml_load_string($this->app()->handle('GET', '/feed')->body));

        $this->post('a', "title: \"Kaputt\\b\"\ndate: 2026-12-01", "Text mit \x08 Steuerzeichen");
        $this->assertNotFalse(simplexml_load_string($this->app()->handle('GET', '/feed')->body));
    }

    public function testSitemapListsHomeArchivePostsAndTags(): void
    {
        $this->post('a', "title: A\ndate: 2026-12-01\ntags: [php]");
        $res = $this->app()->handle('GET', '/sitemap.xml');

        $this->assertSame('application/xml; charset=utf-8', $res->headers['Content-Type']);
        $xml = simplexml_load_string($res->body);
        $this->assertNotFalse($xml);
        $xml->registerXPathNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $locs = array_map('strval', $xml->xpath('//s:loc'));
        $this->assertEqualsCanonicalizing(
            ['https://example.org/', 'https://example.org/archiv', 'https://example.org/blog/a', 'https://example.org/tag/php'],
            $locs,
        );
    }

    public function testSidebarShowsRecentPostsTagsAndArchiveYearsWithCountsOnEveryPage(): void
    {
        $this->post('a', "title: Alt\ndate: 2025-03-01\ntags: [PHP, Über uns]");
        $this->post('b', "title: Neu\ndate: 2026-06-01\ntags: [PHP]");
        $this->post('entwurf', "title: Geheim\ndate: 2026-06-02\ndraft: true\ntags: [Geheim]");

        foreach (['/', '/blog/a', '/tag/php', '/archiv', '/gibt-es-nicht'] as $path) {
            $body = $this->app()->handle('GET', $path)->body;

            $this->assertStringContainsString('<aside', $body, $path);
            $this->assertLink($body, '/blog/b', 'Neu', $path);
            $this->assertLink($body, '/tag/php', 'PHP', $path);
            $this->assertLink($body, '/tag/ueber-uns', 'Über uns', $path);
            $this->assertLink($body, '/archiv#2026', '2026', $path);
            $this->assertLink($body, '/archiv#2025', '2025', $path);
            $this->assertMatchesRegularExpression('#>2026</a><span[^>]*>1</span>#', $body, "$path: Anzahl 2026");
            $this->assertMatchesRegularExpression('#>2025</a><span[^>]*>1</span>#', $body, "$path: Anzahl 2025");
            $this->assertStringNotContainsString('Geheim', $body, "$path: Entwurf darf nirgends auftauchen");
        }
    }

    public function testEntriesLinkOnceByTitleAndShowTagsInTheMetaLine(): void
    {
        $this->post('a', "title: Alt\ndate: 2026-03-01\nsummary: Kurz.\ntags: [PHP]");
        $body = $this->app()->handle('GET', '/')->body;

        $this->assertLink($this->main($body), '/blog/a', 'Alt');
        $this->assertStringNotContainsString('Weiterlesen', $this->main($body), 'der Titel ist der Link, ein zweiter daneben ist doppelt');
        $this->assertLink($body, '/tag/php', 'PHP');
    }

    public function testArchiveYearsHaveAnchors(): void
    {
        $this->post('a', "title: Alt\ndate: 2026-03-01");

        $this->assertStringContainsString('<h2 id="2026"', $this->main($this->app()->handle('GET', '/archiv')->body));
    }


    // ---------- Kategorien und Suche ----------

    public function testCategoryPageListsOnlyThatCategory(): void
    {
        $this->post('a', "title: Zypern\ndate: 2026-12-01\ncategory: Reisen");
        $this->post('b', "title: Kuchen\ndate: 2026-12-02\ncategory: Küche");

        $res = $this->app()->handle('GET', '/kategorie/reisen');
        $main = $this->main($res->body);

        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('Zypern', $main);
        $this->assertStringNotContainsString('Kuchen', $main);
        $this->assertStringContainsString('<h1', $main);
        $this->assertStringContainsString('Reisen', $main);
        $this->assertSame(404, $this->app()->handle('GET', '/kategorie/gibt-es-nicht')->status);
    }

    public function testEntryMetaLinksTheCategoryAndSidebarCountsCategories(): void
    {
        $this->post('a', "title: Zypern\ndate: 2026-12-01\ncategory: Reisen");
        $this->post('b', "title: Kreta\ndate: 2026-12-02\ncategory: Reisen");

        $body = $this->app()->handle('GET', '/')->body;

        $this->assertLink($this->main($body), '/kategorie/reisen', 'Reisen');
        $this->assertMatchesRegularExpression('#<aside.*Kategorien.*href="/kategorie/reisen".*Reisen.*>2</span>#s', $body);
    }

    public function testSidebarHasNoCategoryBlockWithoutCategories(): void
    {
        $this->post('a', "title: Ohne\ndate: 2026-12-01");

        $this->assertStringNotContainsString('Kategorien', $this->app()->handle('GET', '/')->body);
    }

    public function testHeaderHasASearchForm(): void
    {
        $body = $this->app()->handle('GET', '/')->body;

        $this->assertMatchesRegularExpression('#<form action="/suche" method="get" role="search"[^>]*>\s*<label for="q"[^>]*>Suche</label>.*?<input type="search" id="q" name="q"#s', $body);
    }

    public function testSearchListsMatchesAndKeepsTheQueryInTheField(): void
    {
        $this->post('a', "title: Rhabarberkuchen\ndate: 2026-12-01");
        $this->post('b', "title: Reisebericht\ndate: 2026-12-02");

        $res = $this->app()->handle('GET', '/suche', 'q=rhabarber');
        $main = $this->main($res->body);

        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('Rhabarberkuchen', $main);
        $this->assertStringNotContainsString('Reisebericht', $main);
        $this->assertStringContainsString('1 Treffer', $main);
        $this->assertStringContainsString('value="rhabarber"', $res->body);
        $this->assertStringContainsString('<meta name="robots" content="noindex">', $res->body);
    }

    public function testSearchWithoutMatchesSaysSo(): void
    {
        $this->post('a', "title: Etwas\ndate: 2026-12-01");

        $res = $this->app()->handle('GET', '/suche', 'q=zzz');

        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('Keine Treffer für „zzz“', $this->main($res->body));
    }

    public function testSearchEscapesTheQueryAndToleratesNonStrings(): void
    {
        $res = $this->app()->handle('GET', '/suche', 'q=%3Cscript%3Ealert(1)%3C/script%3E');
        $this->assertStringNotContainsString('<script>alert', $res->body);
        $this->assertStringContainsString('&lt;script&gt;', $res->body);

        $this->assertSame(200, $this->app()->handle('GET', '/suche', 'q[]=x')->status);
        $this->assertStringNotContainsString('noindex', $this->app()->handle('GET', '/')->body);
    }


    // ---------- Statische Seiten ----------

    private function page(string $slug, string $front, string $body = 'Inhalt'): void
    {
        @mkdir("$this->tmp/static/$slug", 0o777, true);
        file_put_contents("$this->tmp/static/$slug/page.md", "---\n$front\n---\n$body");
    }

    public function testStaticPageIsServedAtItsSlug(): void
    {
        $this->page('impressum', 'title: Impressum', 'Angaben nach **§ 5 DDG**');

        $res = $this->app()->handle('GET', '/impressum');

        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('<h1', $this->main($res->body));
        $this->assertStringContainsString('Impressum', $this->main($res->body));
        $this->assertStringContainsString('<strong>§ 5 DDG</strong>', $res->body);
        $this->assertStringContainsString('<link rel="canonical" href="https://example.org/impressum">', $res->body);
        $this->assertStringContainsString('<title>Impressum – Kopfsalat</title>', $res->body);
    }

    public function testPostSlugStillRedirectsAndUnknownSlugIs404(): void
    {
        $this->post('hallo', "title: Hallo\ndate: 2026-12-01");
        $this->page('hallo', 'title: Seite mit gleichem Namen');

        $this->assertSame(301, $this->app()->handle('GET', '/hallo')->status);
        $this->assertSame(404, $this->app()->handle('GET', '/gibt-es-nicht')->status);
    }

    public function testNavAndFooterShowOnlyFlaggedPagesInOrder(): void
    {
        $this->page('ueber', "title: Über mich\nnav: true\norder: 2");
        $this->page('kontakt', "title: Kontakt\nnav: true\norder: 1");
        $this->page('impressum', "title: Impressum\nfooter: true");
        $this->page('versteckt', 'title: Versteckt');

        $body = $this->app()->handle('GET', '/')->body;
        preg_match('#<nav.*?</nav>#s', $body, $nav);
        preg_match('#<footer.*?</footer>#s', $body, $footer);

        $this->assertLessThan(strpos($nav[0], 'Über mich'), strpos($nav[0], 'Kontakt'));
        $this->assertLink($nav[0], '/ueber', '<span>Über mich</span>');
        $this->assertStringNotContainsString('Impressum', $nav[0]);
        $this->assertLink($footer[0], '/impressum', 'Impressum');
        $this->assertStringNotContainsString('Versteckt', $body);
    }

    public function testSitemapListsStaticPages(): void
    {
        $this->page('impressum', 'title: Impressum');

        $this->assertStringContainsString('<loc>https://example.org/impressum</loc>', $this->app()->handle('GET', '/sitemap.xml')->body);
    }


    // ---------- Inhaltsverzeichnis und verwandte Beiträge ----------

    public function testLongPostGetsATableOfContents(): void
    {
        $this->post('lang', "title: Lang\ndate: 2026-12-01", "## Eins\n\ntext\n\n## Zwei\n\ntext\n\n### Zwei a\n\ntext\n\n## Drei\n\ntext");
        $body = $this->app()->handle('GET', '/blog/lang')->body;

        $this->assertMatchesRegularExpression('#<nav aria-labelledby="toc-title"[^>]*>\s*<h2 id="toc-title"[^>]*>(?:<svg.*?</svg>)?Inhalt</h2>#s', $body);
        $this->assertLink($body, '#eins', 'Eins');
        $this->assertLink($body, '#zwei-a', 'Zwei a');
    }

    public function testShortPostHasNoTableOfContents(): void
    {
        $this->post('kurz', "title: Kurz\ndate: 2026-12-01", "## Eins\n\ntext\n\n## Zwei\n\ntext");

        $this->assertStringNotContainsString('toc-title', $this->app()->handle('GET', '/blog/kurz')->body);
    }

    public function testPostListsRelatedPostsOnlyWhenThereAreSome(): void
    {
        $this->post('a', "title: Alpha\ndate: 2026-12-01\ntags: [php]");
        $this->post('b', "title: Beta\ndate: 2026-12-02\ntags: [php]");
        $this->post('c', "title: Gamma\ndate: 2026-12-03\ntags: [anders]");

        $withRelated = $this->app()->handle('GET', '/blog/a')->body;
        preg_match('#<section aria-labelledby="related-title".*?</section>#s', $withRelated, $m);

        $this->assertStringContainsString('Ähnliche Beiträge', $m[0] ?? '');
        $this->assertLink($m[0] ?? '', '/blog/b', 'Beta');
        $this->assertStringNotContainsString('Gamma', $m[0] ?? '');
        $this->assertStringNotContainsString('related-title', $this->app()->handle('GET', '/blog/c')->body);
    }


    // ---------- Titelbild ----------

    private function cover(): string
    {
        $img = imagecreatetruecolor(1200, 600);
        $file = $this->tmp . '/cover.png';
        imagepng($img, $file);

        return new Media($this->tmp . '/uploads')->store($file, 'cover.png');
    }

    public function testPostShowsItsCoverImageWithSizesAndAlt(): void
    {
        $name = $this->cover();
        $this->post('mit-bild', "title: Mit Bild\ndate: 2026-12-01\nimage: $name\nimage_alt: Ein roter Himmel");

        $body = $this->app()->handle('GET', '/blog/mit-bild')->body;

        $this->assertMatchesRegularExpression('#<img src="/uploads/' . $name . '-960\.webp" srcset="[^"]*' . $name . '-480\.webp 480w[^"]*" sizes="[^"]+" width="960" height="480" alt="Ein roter Himmel"#', $body);
        $this->assertStringContainsString('<meta property="og:image" content="https://example.org/uploads/' . $name . '-960.webp">', $body);
    }

    public function testPostWithoutOrWithMissingImageShowsNoImage(): void
    {
        $this->post('ohne', "title: Ohne\ndate: 2026-12-01");
        $this->post('kaputt', "title: Kaputt\ndate: 2026-12-02\nimage: gibt-es-nicht\nimage_alt: x");

        foreach (['ohne', 'kaputt'] as $slug) {
            $body = $this->app()->handle('GET', "/blog/$slug")->body;
            $this->assertStringNotContainsString('<img', $body);
            $this->assertStringNotContainsString('og:image', $body);
        }
    }


    // ---------- Profil ----------

    public function testSidebarShowsTheAuthorBlockWithEscapedTextAndSocialLinks(): void
    {
        $site = ['author' => 'Alex <b>', 'bio' => 'Schreibt & denkt.', 'github' => 'https://github.com/alex', 'website' => 'https://example.org'];
        $body = $this->app(site: $site)->handle('GET', '/')->body;
        preg_match('#<section aria-labelledby="author-title".*?</section>#s', $body, $m);

        $this->assertStringContainsString('Alex &lt;b&gt;', $m[0] ?? '');
        $this->assertStringContainsString('Schreibt &amp; denkt.', $m[0] ?? '');
        $this->assertMatchesRegularExpression('#<a href="https://github.com/alex" rel="me[^"]*"[^>]*>.*?GitHub</span></a>#', $m[0] ?? '');
        $this->assertMatchesRegularExpression('#<a href="https://example.org" rel="me[^"]*"[^>]*>.*?Website</span></a>#', $m[0] ?? '');
        $this->assertStringNotContainsString('Mastodon', $m[0] ?? '');
    }

    public function testPostNamesItsAuthorAndIntroducesThemBelowTheText(): void
    {
        $this->post('a', "title: Eins\ndate: 2026-12-03");
        $body = $this->app(site: ['author' => 'Alex <b>', 'bio' => 'Schreibt & denkt.', 'github' => 'https://github.com/alex'])->handle('GET', '/blog/a')->body;

        $this->assertMatchesRegularExpression('#<p class="meta[^"]*">\s*<a href="\#autor"[^>]*>Alex &lt;b&gt;</a>#', $body);
        preg_match('#<section id="autor".*?</section>#s', $body, $m);
        $this->assertStringContainsString('Alex &lt;b&gt;', $m[0] ?? '');
        $this->assertStringContainsString('Schreibt &amp; denkt.', $m[0] ?? '');
        $this->assertMatchesRegularExpression('#<a href="https://github.com/alex" rel="me noopener"[^>]*>.*?<span class="sr-only">GitHub</span></a>#', $m[0] ?? '');
        $this->assertStringNotContainsString('author-title', $body, 'nicht noch einmal in der Seitenleiste');
    }

    public function testPostWithoutAuthorNameShowsNoAuthor(): void
    {
        $this->post('a', "title: Eins\ndate: 2026-12-03");

        $this->assertStringNotContainsString('autor"', $this->app()->handle('GET', '/blog/a')->body);
    }

    public function testDashboardButtonStaysHiddenUntilTheScriptKnowsTheAdmin(): void
    {
        $this->assertMatchesRegularExpression('#<a href="/admin" rel="nofollow" data-dashboard hidden class="float-link">.*?Dashboard</a>#', $this->app()->handle('GET', '/')->body);
    }

    public function testEverySidebarHeadingHasAnIcon(): void
    {
        $body = $this->app(site: ['author' => 'Alex'])->handle('GET', '/')->body;
        preg_match_all('#<h2[^>]*class="side-title">(.*?)</h2>#s', $body, $m);

        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $heading) {
            $this->assertStringStartsWith('<svg', $heading);
        }
    }

    public function testSidebarHasNoAuthorBlockWithoutProfile(): void
    {
        $this->assertStringNotContainsString('author-title', $this->app()->handle('GET', '/')->body);
    }


    // ---------- Module (Hooks) ----------

    public function testHooksCanAddToHeadFooterAndPostHtml(): void
    {
        $this->post('p', "title: P\ndate: 2026-12-01", 'Text');
        $hooks = new \Blocc\Core\Hooks();
        $hooks->on('head', fn(string $html) => $html . '<meta name="x-modul" content="ja">');
        $hooks->on('footer', fn(string $html) => $html . '<p id="modul-fuss">Fuß</p>');
        $hooks->on('post_html', fn(string $html, string $slug) => $html . "<aside id=\"modul-post\">$slug</aside>");
        $app = $this->app(hooks: $hooks);

        $home = $app->handle('GET', '/')->body;
        $post = $app->handle('GET', '/blog/p')->body;

        $this->assertStringContainsString('<meta name="x-modul" content="ja">', explode('</head>', $home)[0]);
        $this->assertStringContainsString('<p id="modul-fuss">Fuß</p>', explode('<footer', $home)[1]);
        $this->assertStringContainsString('<aside id="modul-post">p</aside>', $post);
        $this->assertStringNotContainsString('modul-post', $home);
    }


    // ---------- Eigene Lese- und Layout-Einstellungen ----------

    private function twoHeadings(): string
    {
        return "## Eins\n\ntext\n\n## Zwei\n\ntext";
    }

    public function testTocThresholdComesFromTheSettings(): void
    {
        $this->post('p', "title: P\ndate: 2026-12-01", $this->twoHeadings());

        $this->assertStringContainsString('toc-title', $this->app(site: ['toc_min' => 2])->handle('GET', '/blog/p')->body);
        $this->assertStringNotContainsString('toc-title', $this->app(site: ['toc_min' => 3])->handle('GET', '/blog/p')->body);
        $this->assertStringNotContainsString('toc-title', $this->app(site: ['toc_min' => 0])->handle('GET', '/blog/p')->body);
    }

    public function testRelatedCountComesFromTheSettings(): void
    {
        foreach (['a', 'b', 'c'] as $slug) {
            $this->post($slug, "title: Post $slug\ndate: 2026-12-0" . (ord($slug) - 96) . "\ntags: [x]");
        }

        $none = $this->app(site: ['related_count' => 0])->handle('GET', '/blog/a')->body;
        $one = $this->app(site: ['related_count' => 1])->handle('GET', '/blog/a')->body;

        $this->assertStringNotContainsString('related-title', $none);
        preg_match('#<section aria-labelledby="related-title".*?</section>#s', $one, $section);
        $this->assertSame(1, preg_match_all('#<li[^>]*><a href="/blog/#', $section[0] ?? ''));
    }

    public function testReadingTimeCanBeSwitchedOff(): void
    {
        $this->post('p', "title: P\ndate: 2026-12-01");

        $this->assertStringContainsString('Min. Lesezeit', $this->app()->handle('GET', '/blog/p')->body);
        $this->assertStringNotContainsString('Lesezeit', $this->app(site: ['reading_time' => false])->handle('GET', '/blog/p')->body);
    }

    public function testSidebarCanBeSwitchedOff(): void
    {
        $with = $this->app()->handle('GET', '/')->body;
        $without = $this->app(site: ['sidebar' => 'none'])->handle('GET', '/')->body;

        $this->assertStringContainsString('<aside', $with);
        $this->assertStringNotContainsString('page-narrow', $with);
        $this->assertStringNotContainsString('<aside', $without);
        $this->assertStringContainsString('page-narrow', $without, 'ohne Leiste rückt die Seite auf Lesebreite zusammen');
    }

    public function testSearchFormCanBeSwitchedOff(): void
    {
        $this->assertStringContainsString('role="search"', $this->app()->handle('GET', '/')->body);
        $this->assertStringNotContainsString('role="search"', $this->app(site: ['show_search' => false])->handle('GET', '/')->body);
    }

    public function testReadingWidthAndFontSizeReachThePageAsVariables(): void
    {
        $this->post('p', "title: P\ndate: 2026-12-01");
        $body = $this->app(site: ['reading_width' => 65, 'font_size' => 19])->handle('GET', '/blog/p')->body;

        $this->assertStringContainsString('--measure:65ch;--entry-size:19px', $body);
        $this->assertMatchesRegularExpression('#<article class="[^"]*max-w-\(--measure\)[^"]*\[font-size:var\(--entry-size\)\]#', $body);
    }

    public function testSansBodyFontIsMarkedOnTheHtmlElementOnly(): void
    {
        $this->assertStringNotContainsString('data-font', $this->app()->handle('GET', '/')->body);
        $this->assertStringContainsString('<html lang="de" data-font="sans"', $this->app(site: ['body_font' => 'sans'])->handle('GET', '/')->body);
    }


    // ---------- Eigener Code ----------

    public function testCustomCssAndJsAreLinkedAfterTheThemeAssets(): void
    {
        $code = new \Blocc\Models\CustomCode($this->tmp . '/assets');
        $code->save('css', 'a{color:red}');
        $code->save('js', 'void 0;');

        $body = $this->app(custom: $code)->handle('GET', '/')->body;

        $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="/assets/classic\.css[^"]*">\s*<link rel="stylesheet" href="/assets/eigen\.css\?v=[0-9a-f]{8}">#', $body);
        $this->assertMatchesRegularExpression('#<script src="/assets/eigen\.js\?v=[0-9a-f]{8}" defer></script>#', $body);
    }

    public function testNothingIsLinkedWithoutCustomCode(): void
    {
        $body = $this->app(custom: new \Blocc\Models\CustomCode($this->tmp . '/assets'))->handle('GET', '/')->body;

        $this->assertStringNotContainsString('eigen.', $body);
        $this->assertStringNotContainsString('eigen.', $this->app()->handle('GET', '/')->body);
    }


    // ---------- Adressen des alten Blogs, robots.txt, Feed, Sitemap ----------

    public function testOldPageAddressRedirectsToThePage(): void
    {
        $this->page('impressum', 'title: Impressum');

        $res = $this->app()->handle('GET', '/seite/impressum');

        $this->assertSame(301, $res->status);
        $this->assertSame('/impressum', $res->headers['Location']);
        $this->assertSame(404, $this->app()->handle('GET', '/seite/gibt-es-nicht')->status);
        $this->assertSame(404, $this->app()->handle('GET', '/seite/99')->status, 'Zahlen bleiben Blätterseiten');
    }

    public function testRobotsTxtPointsToTheSitemapAndKeepsAdminOut(): void
    {
        $res = $this->app()->handle('GET', '/robots.txt');

        $this->assertSame(200, $res->status);
        $this->assertStringStartsWith('text/plain', $res->headers['Content-Type']);
        $this->assertStringContainsString("User-agent: *\n", $res->body);
        $this->assertStringContainsString("Disallow: /admin\n", $res->body);
        $this->assertStringNotContainsString('/suche', $res->body, 'gesperrte Seiten kann Google nicht lesen und sieht das noindex der Suche nie');
        $this->assertStringContainsString("Sitemap: https://example.org/sitemap.xml\n", $res->body);
    }

    public function testAtomFeedHasAnAuthorAsTheSpecDemands(): void
    {
        $this->post('a', "title: A\ndate: 2026-12-01");

        $named = simplexml_load_string($this->app(site: ['author' => 'Alex Muster'])->handle('GET', '/feed')->body);
        $fallback = simplexml_load_string($this->app()->handle('GET', '/feed')->body);

        $this->assertSame('Alex Muster', (string) $named->author->name);
        $this->assertSame('Kopfsalat', (string) $fallback->author->name, 'ohne Autor gilt der Blogtitel');
    }

    public function testSitemapListsCategories(): void
    {
        $this->post('a', "title: A\ndate: 2026-12-01\ncategory: Küche & Garten");

        $this->assertStringContainsString('<loc>https://example.org/kategorie/kueche-garten</loc>', $this->app()->handle('GET', '/sitemap.xml')->body);
    }


    // ---------- Auszug, Meta-Tags, Titelbild in Karten, Blättern ----------

    public function testCardsShowAnAutomaticExcerptWhenThereIsNoSummary(): void
    {
        $this->post('a', "title: A\ndate: 2026-12-01", "Das ist der **erste** Absatz des Beitrags.\n\nZweiter.");

        $body = $this->main($this->app()->handle('GET', '/')->body);

        $this->assertStringContainsString('Das ist der erste Absatz des Beitrags.', $body);
        $this->assertStringNotContainsString('**', $body);
    }

    public function testPostMetaDescriptionIsTheExcerptAndSocialTagsExist(): void
    {
        $this->post('a', "title: Mein Titel\ndate: 2026-12-01", 'Ein ausführlicher Anfangstext für die Vorschau.');

        $body = $this->app()->handle('GET', '/blog/a')->body;

        $this->assertStringContainsString('<meta name="description" content="Ein ausführlicher Anfangstext für die Vorschau.">', $body);
        $this->assertStringContainsString('<meta property="og:title" content="Mein Titel">', $body);
        $this->assertStringContainsString('<meta property="og:description" content="Ein ausführlicher Anfangstext für die Vorschau.">', $body);
        $this->assertStringContainsString('<meta property="og:type" content="article">', $body);
        $this->assertStringContainsString('<meta property="og:url" content="https://example.org/blog/a">', $body);
        $this->assertStringContainsString('<meta name="twitter:card" content="summary">', $body);
        $this->assertStringContainsString('<meta property="og:type" content="website">', $this->app()->handle('GET', '/')->body);
    }

    public function testCardsShowTheCoverImageWithAltText(): void
    {
        $media = new \Blocc\Models\Media($this->tmp . '/uploads');
        $file = $this->tmp . '/c.png';
        imagepng(imagecreatetruecolor(1200, 600), $file);
        $name = $media->store($file, 'Titel.png');
        $this->post('a', "title: A\ndate: 2026-12-01\nimage: $name\nimage_alt: Ein Bild", 'x');

        $body = $this->main($this->app()->handle('GET', '/')->body);

        $this->assertMatchesRegularExpression('#<a href="/blog/a"[^>]*><img src="/uploads/' . $name . '-\d+\.webp"[^>]*alt="Ein Bild"[^>]*loading="eager" fetchpriority="high"#', $body, 'das erste Bild ist meist das größte sichtbare: nicht verzögern');
        $this->assertStringContainsString('content="summary_large_image"', $this->app()->handle('GET', '/blog/a')->body);
    }

    public function testCategoryAndTagPagesPaginateByPerPage(): void
    {
        foreach ([1, 2, 3] as $i) {
            $this->post("p$i", "title: Beitrag $i\ndate: 2026-12-0$i\ncategory: Blog\ntags: [php]");
        }
        $app = $this->app(perPage: 2);

        foreach (['/kategorie/blog', '/tag/php'] as $base) {
            $first = $app->handle('GET', $base)->body;
            $this->assertStringContainsString("<a href=\"$base/seite/2\" rel=\"next\"", $first, $base);
            $this->assertStringNotContainsString('rel="prev"', $first);
            $second = $app->handle('GET', "$base/seite/2");
            $this->assertSame(200, $second->status, $base);
            $this->assertStringContainsString("<a href=\"$base\" rel=\"prev\"", $second->body);
            $this->assertStringContainsString("<link rel=\"canonical\" href=\"https://example.org$base/seite/2\">", $second->body);
            $this->assertSame(404, $app->handle('GET', "$base/seite/3")->status);
            $this->assertSame(301, $app->handle('GET', "$base/seite/1")->status);
            $this->assertSame($base, $app->handle('GET', "$base/seite/1")->headers['Location']);
        }
        $this->assertSame(2, substr_count($this->main($app->handle('GET', '/kategorie/blog')->body), '<article'));
    }

    public function testSearchPaginatesWithAQueryParameter(): void
    {
        foreach ([1, 2, 3] as $i) {
            $this->post("p$i", "title: Suchtreffer $i\ndate: 2026-12-0$i");
        }
        $app = $this->app(perPage: 2);

        $first = $app->handle('GET', '/suche', 'q=suchtreffer')->body;
        $second = $app->handle('GET', '/suche', 'q=suchtreffer&seite=2');

        $this->assertStringContainsString('href="/suche?q=suchtreffer&amp;seite=2" rel="next"', $first);
        $this->assertSame(200, $second->status);
        $this->assertSame(1, substr_count($this->main($second->body), '<article'));
        $this->assertStringContainsString('href="/suche?q=suchtreffer" rel="prev"', $second->body);
    }


    // ---------- Vorschau für den Admin ----------

    public function testPreviewShowsDraftsAndFuturePostsWithANoticeAndNoIndex(): void
    {
        $this->post('skizze', "title: Meine Skizze\ndate: 2026-12-01\ndraft: true", 'Geheim');
        $this->post('bald', "title: Bald\ndate: 2030-01-01", 'Später');

        $this->assertSame(404, $this->app()->handle('GET', '/blog/skizze')->status, 'öffentlich bleibt der Entwurf unsichtbar');
        foreach (['skizze', 'bald'] as $slug) {
            $res = $this->app()->preview($slug);

            $this->assertNotNull($res);
            $this->assertSame(200, $res->status);
            $this->assertStringContainsString('role="note"', $res->body);
            $this->assertStringContainsString('Vorschau', $res->body);
            $this->assertStringContainsString('<meta name="robots" content="noindex,nofollow">', $res->body);
            $this->assertSame('no-store', $res->headers['Cache-Control']);
        }
        $this->assertStringContainsString('Geheim', $this->app()->preview('skizze')->body);
        $this->assertNull($this->app()->preview('gibt-es-nicht'));
    }

    public function testPublicPostsHaveNoPreviewNotice(): void
    {
        $this->post('a', "title: A\ndate: 2026-12-01");

        $this->assertStringNotContainsString('role="note"', $this->app()->handle('GET', '/blog/a')->body);
    }


    // ---------- Orientierung, Suche kompakt ----------

    public function testTheCurrentPublicPageIsMarkedInTheNavigation(): void
    {
        $this->page('ueber', 'title: Über uns', 'x');
        $this->post('a', "title: A\ndate: 2026-12-01");
        $current = function (string $path): array {
            preg_match_all('#<a[^>]*aria-current="page"[^>]*>(.*?)</a>#s', $this->app()->handle('GET', $path)->body, $m);

            return array_map(fn(string $html) => trim(strip_tags($html)), $m[1]);
        };

        $this->assertSame(['Start'], $current('/'));
        $this->assertSame(['Archiv'], $current('/archiv'));
        $this->assertSame([], $current('/blog/a'));
    }

    public function testSearchResultsAreCompactWithoutCoverImages(): void
    {
        $media = new \Blocc\Models\Media($this->tmp . '/uploads');
        $file = $this->tmp . '/c.png';
        imagepng(imagecreatetruecolor(1200, 600), $file);
        $name = $media->store($file, 'Titel.png');
        $this->post('a', "title: Treffer A\ndate: 2026-12-01\nimage: $name\nimage_alt: Bild", 'x');

        $this->assertStringNotContainsString('<img', $this->main($this->app()->handle('GET', '/suche', 'q=treffer')->body));
        $this->assertStringContainsString('<img', $this->main($this->app()->handle('GET', '/')->body), 'auf der Startseite bleibt das Bild');
    }

    // ---------- Beitrag: strukturierte Daten, Lesefortschritt, Kopieren ----------

    public function testPostCarriesStructuredDataThatCannotBreakOutOfItsScriptTag(): void
    {
        $this->post('ld', "title: 'Hallo </script><b>x</b>'\ndate: 2026-12-01\ntags: [php, blog]\nsummary: Kurz", 'Text');
        $body = $this->app(site: ['author' => 'Alex'])->handle('GET', '/blog/ld')->body;

        preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $body, $m);
        $data = json_decode($m[1] ?? '', true);

        $this->assertIsArray($data);
        $this->assertSame('BlogPosting', $data['@type']);
        $this->assertSame('Hallo </script><b>x</b>', $data['headline']);
        $this->assertSame('https://example.org/blog/ld', $data['mainEntityOfPage']);
        $this->assertSame('Alex', $data['author']['name']);
        $this->assertSame(['php', 'blog'], $data['keywords']);
        $this->assertStringNotContainsString('</script><b>', $body, 'im Titel maskiert, nirgends roh');
        $this->assertStringNotContainsString('application/ld+json', $this->app()->handle('GET', '/')->body);
    }

    public function testPostHasReadingProgressAndACopyLinkButton(): void
    {
        $this->post('p', "title: P\ndate: 2026-12-01");
        $body = $this->app()->handle('GET', '/blog/p')->body;

        $this->assertStringContainsString('x-data="progress"', $body);
        $this->assertMatchesRegularExpression('#<button[^>]*x-data="copy"[^>]*data-text="https://example.org/blog/p"[^>]*>.*?Link kopieren#s', $body);
        $this->assertStringNotContainsString('x-data="progress"', $this->app()->handle('GET', '/')->body);
    }

    public function testOldAddressOfARenamedPostRedirectsPermanently(): void
    {
        $this->post('neu', "title: Neu\ndate: 2026-12-01\naliases: [alt]");
        $this->post('geheim', "title: G\ndate: 2026-12-01\ndraft: true\naliases: [versteckt]");

        $res = $this->app()->handle('GET', '/blog/alt');

        $this->assertSame(301, $res->status);
        $this->assertSame('/blog/neu', $res->headers['Location']);
        $this->assertSame(404, $this->app()->handle('GET', '/blog/versteckt')->status);
    }

    public function testDraftPagesAreNotPublicNorInMenuFooterOrSitemap(): void
    {
        $this->page('geheim', "title: Geheim\nnav: true\nfooter: true\ndraft: true");
        $app = $this->app();

        $this->assertSame(404, $app->handle('GET', '/geheim')->status);
        $this->assertStringNotContainsString('Geheim', $app->handle('GET', '/')->body);
        $this->assertStringNotContainsString('/geheim', $app->handle('GET', '/sitemap.xml')->body);
    }

    public function testModulesCanServeTheirOwnPathsButNeverOverrideCoreRoutesOrContent(): void
    {
        $this->post('hallo', "title: Hallo\ndate: 2026-01-01");
        $hooks = new \Blocc\Core\Hooks();
        $hooks->route('/llms.txt', fn() => new \Blocc\Core\Response(200, 'für Maschinen', ['Content-Type' => 'text/plain; charset=utf-8']));
        $hooks->route('/newsletter', fn() => new \Blocc\Core\Response(200, 'Anmeldung'));
        $hooks->route('/feed', fn() => new \Blocc\Core\Response(200, 'gekapert'));
        $hooks->route('/hallo', fn() => new \Blocc\Core\Response(200, 'gekapert'));
        $app = $this->app(hooks: $hooks);

        $this->assertSame('für Maschinen', $app->handle('GET', '/llms.txt')->body);
        $this->assertSame('Anmeldung', $app->handle('GET', '/newsletter')->body);
        $this->assertStringContainsString('<feed', $app->handle('GET', '/feed')->body);
        $this->assertSame(301, $app->handle('GET', '/hallo')->status);
        $this->assertSame(404, $app->handle('GET', '/gibts-nicht')->status);
    }

    public function testModulesCanAddHtmlAfterAPostAndInTheSidebar(): void
    {
        $this->post('hallo', "title: Hallo\ndate: 2026-01-01");
        $hooks = new \Blocc\Core\Hooks();
        $hooks->on('post_after', fn(string $html, string $slug): string => $html . "<p>Danach $slug</p>");
        $hooks->on('sidebar', fn(string $html): string => $html . '<section>Eigener Block</section>');
        $app = $this->app(hooks: $hooks);

        $post = $app->handle('GET', '/blog/hallo')->body;
        $this->assertStringContainsString('<p>Danach hallo</p>', $post);
        $this->assertStringContainsString('<section>Eigener Block</section>', $post);
        $this->assertStringContainsString('<section>Eigener Block</section>', $app->handle('GET', '/')->body);
    }

    public function testThePagerEndsInALinkToTheArchiveOnTheLastPage(): void
    {
        $this->post('a', "title: Eins\ndate: 2026-12-03");
        $this->post('b', "title: Zwei\ndate: 2026-12-02");
        $this->post('c', "title: Drei\ndate: 2026-12-01");
        $app = $this->app(perPage: 2);

        $this->assertStringNotContainsString('href="/archiv"', $this->main($app->handle('GET', '/')->body), 'solange es weitergeht, kein Archiv-Link im Pager');
        $last = $app->handle('GET', '/seite/2')->body;
        $this->assertMatchesRegularExpression('#<nav[^>]*aria-label="Seiten".*href="/archiv".*</nav>#s', $last);
        $this->assertStringNotContainsString('rel="next"', $last);
    }

    public function testTheSidebarDoesNotRepeatTheHomeListAndTheFeedLink(): void
    {
        $this->post('a', "title: Eins\ndate: 2026-12-03");
        $app = $this->app();
        preg_match('#<aside.*</aside>#s', $app->handle('GET', '/')->body, $home);
        preg_match('#<aside.*</aside>#s', $app->handle('GET', '/archiv')->body, $archive);

        $this->assertStringNotContainsString('Neueste Beiträge', $home[0]);
        $this->assertStringContainsString('Neueste Beiträge', $archive[0]);
        $this->assertStringNotContainsString('href="/feed"', $archive[0], 'der Feed steht schon im Menü');
    }

    public function testTheSidebarCanBeHiddenByTheReader(): void
    {
        $this->post('a', "title: Eins\ndate: 2026-12-03");
        $body = $this->app()->handle('GET', '/')->body;

        $this->assertStringContainsString('<aside id="sidebar"', $body);
        $this->assertMatchesRegularExpression('#<h2 class="side-title"><svg.*?</svg>Archiv</h2>#s', $body, 'Überschriften in der Leiste tragen ihr Icon');
        $this->assertMatchesRegularExpression('#<button type="button" x-data="aside" @click="toggle" :aria-expanded="open" aria-controls="sidebar"[^>]*>.*?<span class="sr-only" x-text="label">Seitenleiste ausblenden</span></button>#s', $body);
        $this->assertStringNotContainsString('x-data="aside"', $this->app(site: ['sidebar' => 'none'])->handle('GET', '/')->body, 'ohne Leiste kein Knopf');
    }

    public function testEveryPageHasABackToTopLink(): void
    {
        $this->post('a', "title: Eins\ndate: 2026-12-03");
        foreach (['/', '/blog/a', '/archiv'] as $path) {
            $body = $this->app()->handle('GET', $path)->body;
            $this->assertMatchesRegularExpression('#<a href="\#top" x-data="totop"[^>]*>.*?<span class="sr-only">Nach oben</span></a>#s', $body, $path);
        }
        $icons = (string) file_get_contents(__DIR__ . '/../public/assets/icons.svg');
        $this->assertStringContainsString('id="arrow-up"', $icons);
        $this->assertStringContainsString('id="panel-right"', $icons);
    }

    public function testPostsLinkToTheirOlderAndNewerNeighbour(): void
    {
        $this->post('neu', "title: Neuester\ndate: 2026-12-03");
        $this->post('mitte', "title: Mittlerer\ndate: 2026-12-02");
        $this->post('alt', "title: Ältester\ndate: 2026-12-01");
        $app = $this->app();

        $mid = $app->handle('GET', '/blog/mitte')->body;
        $this->assertMatchesRegularExpression('#<a href="/blog/alt" rel="prev"[^>]*>.*?Vorheriger Beitrag.*?Ältester#s', $mid);
        $this->assertMatchesRegularExpression('#<a href="/blog/neu" rel="next"[^>]*>.*?Nächster Beitrag.*?Neuester#s', $mid);

        $newest = $app->handle('GET', '/blog/neu')->body;
        $this->assertStringNotContainsString('rel="next"', $newest);
        $this->assertStringContainsString('rel="prev"', $newest);
        $this->assertStringNotContainsString('rel="prev"', $app->handle('GET', '/blog/alt')->body);
    }

    public function testDraftsAndFutureDatesNeverAppearAsNeighbours(): void
    {
        $this->post('a', "title: Eins\ndate: 2026-12-03");
        $this->post('b', "title: Entwurf\ndate: 2026-12-02\ndraft: true");
        $this->post('c', "title: Zukunft\ndate: 2027-06-01");
        $this->post('d', "title: Vier\ndate: 2026-12-01");

        $body = $this->app()->handle('GET', '/blog/a')->body;

        $this->assertStringContainsString('href="/blog/d" rel="prev"', $body);
        $this->assertStringNotContainsString('Entwurf', $body);
        $this->assertStringNotContainsString('Zukunft', $body);
    }

    public function testTheUpdatedDateOnlyShowsWhenItDiffersFromThePublicationDay(): void
    {
        $this->post('gleich', "title: Gleich\ndate: 2026-12-01 10:00\nupdated: 2026-12-01 18:00");
        $this->post('spaeter', "title: Später\ndate: 2026-12-01 10:00\nupdated: 2026-12-05 09:00");
        $app = $this->app();

        $this->assertStringNotContainsString('aktualisiert', $app->handle('GET', '/blog/gleich')->body);
        $this->assertStringContainsString('aktualisiert', $app->handle('GET', '/blog/spaeter')->body);
    }

    public function testOnlyTheFirstCardImageLoadsEagerAndThePostCoverGetsHighPriority(): void
    {
        $media = new \Blocc\Models\Media($this->tmp . '/uploads');
        $file = $this->tmp . '/c.png';
        imagepng(imagecreatetruecolor(1200, 600), $file);
        $name = $media->store($file, 'Titel.png');
        $this->post('a', "title: A\ndate: 2026-12-02\nimage: $name\nimage_alt: Eins", 'x');
        $this->post('b', "title: B\ndate: 2026-12-01\nimage: $name\nimage_alt: Zwei", 'x');
        $app = $this->app();

        $home = $this->main($app->handle('GET', '/')->body);
        $this->assertSame(1, substr_count($home, 'loading="eager"'));
        $this->assertSame(1, substr_count($home, 'loading="lazy"'));
        $this->assertStringContainsString('fetchpriority="high"', $app->handle('GET', '/blog/a')->body);
    }

    public function testTheLogoReplacesTheNameInTheHeaderWithTheNameAsAltText(): void
    {
        $media = new \Blocc\Models\Media($this->tmp . '/uploads');
        $file = $this->tmp . '/c.png';
        imagepng(imagecreatetruecolor(400, 100), $file);
        $light = $media->store($file, 'Hell.png');
        $dark = $media->store($file, 'Dunkel.png');
        $header = function (array $site): string {
            $app = $this->app(site: $site);
            preg_match('#<header.*?<nav#s', $app->handle('GET', '/')->body, $m);

            return $m[0];
        };

        $this->assertStringNotContainsString('<img', $header([]));
        $this->assertStringNotContainsString('<img', $header(['logo' => 'gibt-es-nicht']), 'fehlt die Datei, steht der Name da');
        $this->assertStringNotContainsString('<img', $header(['logo_dark' => $dark]), 'die dunkle Variante braucht das Logo');

        $one = $header(['logo' => $light]);
        $this->assertSame(1, preg_match_all('#<img[^>]*alt="[^"]+"#', $one));
        $this->assertStringNotContainsString('dark:hidden', $one, 'ohne dunkle Variante gilt das Logo in beiden Schemata');

        $two = $header(['logo' => $light, 'logo_dark' => $dark]);
        $this->assertMatchesRegularExpression('#<img src="/uploads/' . $light . '-[^>]*dark:hidden#', $two);
        $this->assertMatchesRegularExpression('#<img src="/uploads/' . $dark . '-[^>]*class="hidden[^"]*dark:block#', $two);
    }

    public function testTheCoverCarriesTheSameTransitionNameInTheListAndInThePost(): void
    {
        $media = new \Blocc\Models\Media($this->tmp . '/uploads');
        $file = $this->tmp . '/c.png';
        imagepng(imagecreatetruecolor(1200, 600), $file);
        $name = $media->store($file, 'Titel.png');
        $this->post('mein-post', "title: A\ndate: 2026-12-02\nimage: $name\nimage_alt: Eins", 'x');

        foreach (['/', '/blog/mein-post'] as $path) {
            $this->assertSame(1, substr_count($this->app()->handle('GET', $path)->body, 'style="view-transition-name:cover-mein-post"'), $path);
        }
    }

    public function testEveryMenuEntryUsesTheSameLineForHoverAndCurrentPage(): void
    {
        preg_match('#<nav id="site-nav".*?</ul>#s', $this->app()->handle('GET', '/')->body, $m);

        $this->assertGreaterThanOrEqual(3, substr_count($m[0], '<a '));
        $this->assertSame(substr_count($m[0], '<a '), preg_match_all('#<a [^>]*class="nav-link"[^>]*><span>#', $m[0]));
    }

    public function testTheEagerImageIsTheFirstImageEvenWhenTheFirstPostHasNone(): void
    {
        $media = new \Blocc\Models\Media($this->tmp . '/uploads');
        $file = $this->tmp . '/c.png';
        imagepng(imagecreatetruecolor(1200, 600), $file);
        $name = $media->store($file, 'Titel.png');
        $this->post('a', "title: Ohne Bild\ndate: 2026-12-02", 'x');
        $this->post('b', "title: Mit Bild\ndate: 2026-12-01\nimage: $name\nimage_alt: Zwei", 'x');

        $home = $this->main($this->app()->handle('GET', '/')->body);

        $this->assertSame(1, substr_count($home, 'loading="eager"'));
        $this->assertSame(0, substr_count($home, 'loading="lazy"'));
    }

    public function testLongSearchesAreCutToHundredCharacters(): void
    {
        $this->post('a', "title: Rhabarber\ndate: 2026-01-01");
        $body = $this->app()->handle('GET', '/suche', 'q=' . urlencode(str_repeat('ä', 5000)))->body;

        $this->assertStringContainsString('value="' . str_repeat('ä', 100) . '"', $body);
        $this->assertStringContainsString('maxlength="100"', $body);
    }
}
