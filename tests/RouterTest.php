<?php declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Core\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    /** @return iterable<string, array{string, string, array<string, string>}> */
    public static function hits(): iterable
    {
        yield 'home' => ['/', 'home', []];
        yield 'post' => ['/blog/hallo-welt', 'post', ['slug' => 'hallo-welt']];
        yield 'tag' => ['/tag/php', 'tag', ['tag' => 'php']];
        yield 'tag page 2' => ['/tag/php/seite/2', 'tag', ['tag' => 'php', 'page' => '2']];
        yield 'category page 3' => ['/kategorie/blog/seite/3', 'category', ['category' => 'blog', 'page' => '3']];
        yield 'page' => ['/seite/2', 'page', ['page' => '2']];
        yield 'old page url' => ['/seite/impressum', 'oldpage', ['slug' => 'impressum']];
        yield 'robots' => ['/robots.txt', 'robots', []];
        yield 'archive' => ['/archiv', 'archive', []];
        yield 'feed' => ['/feed', 'feed', []];
        yield 'sitemap' => ['/sitemap.xml', 'sitemap', []];
        yield 'legacy short url' => ['/hallo-welt', 'legacy', ['slug' => 'hallo-welt']];
    }

    /** @param array<string, string> $params */
    #[DataProvider('hits')]
    public function testMatches(string $path, string $name, array $params): void
    {
        $route = (new Router())->match($path);

        $this->assertNotNull($route, $path);
        $this->assertSame($name, $route->name);
        $this->assertSame($params, $route->params);
    }

    /** @return iterable<string, array{string}> */
    public static function misses(): iterable
    {
        yield 'uppercase slug' => ['/blog/Gross'];
        yield 'empty slug' => ['/blog/'];
        yield 'traversal' => ['/blog/../etc'];
        yield 'deep path' => ['/a/b/c'];
        yield 'trailing slash is not canonical' => ['/archiv/'];
        yield 'empty' => [''];
    }

    #[DataProvider('misses')]
    public function testMisses(string $path): void
    {
        $this->assertNull((new Router())->match($path), $path);
    }

    public function testFixedRoutesWinOverLegacyShortUrl(): void
    {
        $this->assertSame('archive', (new Router())->match('/archiv')?->name);
        $this->assertSame('feed', (new Router())->match('/feed')?->name);
    }
}
