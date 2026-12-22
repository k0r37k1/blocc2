<?php declare(strict_types=1);

namespace Blocc\Controllers;

use Blocc\Core\Hooks;
use Blocc\Core\Response;
use Blocc\Core\Router;
use Blocc\Core\Slug;
use Blocc\Models\CustomCode;
use Blocc\Models\Media;
use Blocc\Models\Page;
use Blocc\Models\PageRepository;
use Blocc\Models\Post;
use Blocc\Models\PostRepository;
use Blocc\Views\Markdown;
use Blocc\Views\Syndication;
use Latte\Engine;

/**
 * Nimmt Methode + Pfad, liefert eine Response. Kennt weder globale Variablen noch Ausgabe,
 * dadurch ohne Webserver testbar.
 */
final class BlogController
{
    private const HTML = 'text/html; charset=utf-8';

    /** @param array{title: string, tagline: string, url: string, lang: string, per_page: int, theme: string, accent: string, accent_dark: string, footer_text: string, contact_email: string, author: string, avatar: string, logo: string, logo_dark: string, toc_min: int, related_count: int, reading_time: bool, sidebar: string, reading_width: int, font_size: int, body_font: string, show_search: bool, assets?: array{url: string, file: string}} $site */
    public function __construct(
        private readonly PostRepository $posts,
        private readonly PageRepository $pages,
        private readonly Media $media,
        private readonly Markdown $markdown,
        private readonly Engine $latte,
        private readonly array $site,
        private readonly Router $router = new Router(),
        private readonly Hooks $hooks = new Hooks(),
        private readonly ?CustomCode $custom = null,
    ) {
        $this->latte->addFunction('slug', Slug::make(...));
    }

    public function handle(string $method, string $path, string $query = ''): Response
    {
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            return new Response(405, '', ['Allow' => 'GET, HEAD']);
        }
        $response = $this->dispatch($path, $query);

        return $method === 'HEAD' ? $response->withoutBody() : $response;
    }

    /** Wann der nächste geplante Beitrag erscheint; bis dahin darf der Seiten-Cache gelten. */
    public function nextScheduled(): ?\DateTimeImmutable
    {
        return $this->posts->nextScheduled();
    }

    private function dispatch(string $path, string $query): Response
    {
        $route = $this->router->match($path);

        return match ($route?->name) {
            'home' => $this->listing(1, $path),
            'page' => $this->page((int) $route->params['page']),
            'post' => $this->post($route->params['slug']),
            'tag' => $this->tag($route->params['tag'], isset($route->params['page']) ? (int) $route->params['page'] : null),
            'category' => $this->category($route->params['category'], isset($route->params['page']) ? (int) $route->params['page'] : null),
            'search' => $this->search($query),
            'archive' => $this->archive(),
            'oldpage' => $this->pages->exists($route->params['slug']) ? $this->redirect('/' . $route->params['slug']) : $this->notFound(),
            'robots' => new Response(200, "User-agent: *\nDisallow: /admin\nDisallow: /suche\n\nSitemap: {$this->site['url']}/sitemap.xml\n", ['Content-Type' => 'text/plain; charset=utf-8']),
            'legacy' => $this->legacy($route->params['slug'], $path),
            'feed' => $this->xml('application/atom+xml', Syndication::atom($this->posts->all(), $this->site['title'], $this->site['url'], $this->site['author'] !== '' ? $this->site['author'] : $this->site['title'], $this->feedHtml(...))),
            'sitemap' => $this->xml('application/xml', Syndication::sitemap($this->posts->all(), $this->site['url'], $this->pages->all())),
            default => $this->hooks->respond($path) ?? $this->notFound(),
        };
    }

    /** Feed-Leser kennen die Adresse des Blogs nicht: Bilder und Links brauchen sie davor. */
    private function feedHtml(Post $post): string
    {
        return (string) preg_replace('#\b(src|href)="/(?!/)#', '$1="' . $this->site['url'] . '/', $this->markdown->render($post->body));
    }

    private function page(int $page): Response
    {
        if ($page === 1) {
            return $this->redirect('/');
        }

        return $page <= $this->pageCount() ? $this->listing($page, "/seite/$page") : $this->notFound();
    }

    private function listing(int $page, string $path): Response
    {
        $perPage = $this->site['per_page'];

        return $this->render('home', $path, [
            'posts' => array_slice($this->posts->all(), ($page - 1) * $perPage, $perPage),
            'pager' => $this->pager($page, $this->pageCount(), fn (int $n): string => $n === 1 ? '/' : "/seite/$n"),
            'pageTitle' => $page > 1 ? "Seite $page" : null,
            'description' => $this->site['tagline'],
        ]);
    }

    private function post(string $slug): Response
    {
        $post = $this->posts->find($slug);
        if ($post === null) {
            $moved = $this->posts->findByAlias($slug);

            return $moved === null ? $this->notFound() : new Response(301, '', ['Location' => '/blog/' . $moved->slug]);
        }

        return $this->renderPost($post, false);
    }

    /** Beitrag so zeigen, wie er öffentlich aussähe, auch Entwurf oder geplant. Nur für den Admin, nie im Cache, nie für Suchmaschinen. */
    public function preview(string $slug): ?Response
    {
        $post = $this->posts->get($slug);
        if ($post === null) {
            return null;
        }
        $res = $this->renderPost($post, true);

        return new Response($res->status, $res->body, $res->headers + ['Cache-Control' => 'no-store']);
    }

    private function renderPost(Post $post, bool $preview): Response
    {
        $slug = $post->slug;

        $html = $this->hooks->apply('post_html', $this->markdown->render($post->body), $slug);
        $outline = $this->markdown->outline($html);
        $cover = $post->image === '' ? null : $this->media->info($post->image);

        return $this->render('post', $preview ? null : "/blog/$slug", [
            'preview' => $preview,
            'robots' => $preview ? 'noindex,nofollow' : null,
            'post' => $post,
            'html' => $html,
            'after' => $this->hooks->apply('post_after', '', $slug),
            'cover' => $cover,
            'ogImage' => $cover === null ? null : $this->site['url'] . $cover['src'],
            'outline' => $this->site['toc_min'] > 0 && count(array_filter($outline, fn (array $h) => $h['level'] === 2)) >= $this->site['toc_min'] ? $outline : [],
            'neighbours' => $preview ? ['older' => null, 'newer' => null] : $this->posts->neighbours($post),
            'related' => $this->site['related_count'] > 0 ? $this->posts->related($post, $this->site['related_count']) : [],
            'pageTitle' => $post->title,
            'description' => $post->excerpt() !== '' ? $post->excerpt() : $this->site['tagline'],
            'ogType' => 'article',
            'jsonLd' => $preview ? null : $this->structuredData($post, $cover, $post->excerpt() !== '' ? $post->excerpt() : $this->site['tagline']),
        ]);
    }

    /**
     * schema.org/BlogPosting; JSON_HEX_TAG verhindert, dass ein Titel mit </script> den Skript-Block verlässt.
     *
     * @param array{src: string, srcset: string, width: int, height: int}|null $cover
     */
    private function structuredData(Post $post, ?array $cover, string $description): string
    {
        $author = $this->site['author'] !== '' ? $this->site['author'] : $this->site['title'];
        $data = [
            '@context' => 'https://schema.org',
            '@type' => 'BlogPosting',
            'headline' => $post->title,
            'mainEntityOfPage' => $this->site['url'] . '/blog/' . $post->slug,
            'datePublished' => $post->date->format(\DATE_ATOM),
            'dateModified' => ($post->updated ?? $post->date)->format(\DATE_ATOM),
            'author' => ['@type' => 'Person', 'name' => $author],
            'description' => $description,
        ];
        $cover === null || $data['image'] = $this->site['url'] . $cover['src'];
        $post->tags === [] || $data['keywords'] = $post->tags;

        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    }

    private function tag(string $tag, ?int $page): Response
    {
        $posts = $this->posts->byTag($tag);

        return $posts === []
            ? $this->notFound()
            : $this->listPage('tag', "/tag/$tag", $posts, $page, ['tag' => $tag, 'pageTitle' => "Tag: $tag"]);
    }

    private function category(string $slug, ?int $page): Response
    {
        $posts = $this->posts->byCategory($slug);

        return $posts === []
            ? $this->notFound()
            : $this->listPage('category', "/kategorie/$slug", $posts, $page, ['category' => $posts[0]->category, 'pageTitle' => $posts[0]->category]);
    }

    /**
     * Gefilterte Liste mit Blättern unter {Basis}/seite/{n}. Seite 1 liegt nur unter der Basis, zu große Seiten sind 404.
     *
     * @param list<Post> $posts
     * @param array<string, mixed> $params
     */
    private function listPage(string $template, string $base, array $posts, ?int $page, array $params): Response
    {
        $perPage = $this->site['per_page'];
        $pages = max(1, (int) ceil(count($posts) / $perPage));
        if ($page === 1) {
            return $this->redirect($base);
        }
        $page ??= 1;
        if ($page > $pages) {
            return $this->notFound();
        }
        $url = fn (int $n): string => $n === 1 ? $base : "$base/seite/$n";

        return $this->render($template, $url($page), $params + [
            'posts' => array_slice($posts, ($page - 1) * $perPage, $perPage),
            'pager' => $this->pager($page, $pages, $url),
            'description' => $this->site['tagline'],
        ]);
    }

    /**
     * @param \Closure(int): string $url
     * @return array{page: int, pages: int, prev: ?string, next: ?string}
     */
    private function pager(int $page, int $pages, \Closure $url): array
    {
        return ['page' => $page, 'pages' => $pages, 'prev' => $page > 1 ? $url($page - 1) : null, 'next' => $page < $pages ? $url($page + 1) : null];
    }

    private function search(string $query): Response
    {
        parse_str($query, $params);
        $q = is_string($params['q'] ?? null) ? trim($params['q']) : '';
        $page = is_string($params['seite'] ?? null) && ctype_digit($params['seite']) ? max(1, (int) $params['seite']) : 1;
        $found = $this->posts->search($q);
        $perPage = $this->site['per_page'];
        $pages = max(1, (int) ceil(count($found) / $perPage));
        $url = fn (int $n): string => '/suche?' . http_build_query($n === 1 ? ['q' => $q] : ['q' => $q, 'seite' => $n]);

        return $this->render('search', null, [
            'q' => $q,
            'total' => count($found),
            'posts' => array_slice($found, (min($page, $pages) - 1) * $perPage, $perPage),
            'pager' => $this->pager(min($page, $pages), $pages, $url),
            'pageTitle' => $q === '' ? 'Suche' : "Suche: $q",
            'description' => $this->site['tagline'],
            'robots' => 'noindex',
        ]);
    }

    private function archive(): Response
    {
        $years = [];
        foreach ($this->posts->all() as $post) {
            $years[$post->date->format('Y')][] = $post;
        }

        return $this->render('archive', '/archiv', ['years' => $years, 'pageTitle' => 'Archiv', 'description' => $this->site['tagline']]);
    }

    private function legacy(string $slug, string $path): Response
    {
        if ($this->posts->find($slug) !== null) {
            return $this->redirect("/blog/$slug");
        }
        $page = $this->pages->find($slug);

        return $page === null
            ? $this->hooks->respond($path) ?? $this->notFound()
            : $this->render('staticpage', "/$slug", ['page' => $page, 'html' => $this->markdown->render($page->body), 'pageTitle' => $page->title, 'description' => $this->site['tagline']]);
    }

    private function xml(string $type, string $body): Response
    {
        return new Response(200, $body, ['Content-Type' => "$type; charset=utf-8"]);
    }

    private function notFound(): Response
    {
        return $this->render('notfound', null, ['pageTitle' => 'Nicht gefunden', 'description' => $this->site['tagline']], 404);
    }

    private function redirect(string $to): Response
    {
        return new Response(301, '', ['Location' => $to]);
    }

    /** @param array<string, mixed> $params */
    private function render(string $template, ?string $canonicalPath, array $params, int $status = 200): Response
    {
        $params += [
            'site' => $this->site,
            'canonical' => $canonicalPath === null ? null : $this->site['url'] . $canonicalPath,
            'cssUrl' => $this->cssUrl(),
            'logo' => $this->media->info($this->site['logo']),
            'logoDark' => $this->media->info($this->site['logo_dark']),
            'sidebar' => $this->sidebar(),
            'navPages' => array_values(array_filter($this->pages->all(), fn (Page $p) => $p->nav)),
            'footerPages' => array_values(array_filter($this->pages->all(), fn (Page $p) => $p->footer)),
            'pageTitle' => null,
            'q' => '',
            'ogImage' => null,
            'jsonLd' => null,
            'ogType' => 'website',
            'current' => $canonicalPath,
            'covers' => $this->covers($params['posts'] ?? []),
            'custom' => $this->custom?->urls() ?? ['css' => null, 'js' => null],
            'headExtra' => $this->hooks->apply('head', ''),
            'footerExtra' => $this->hooks->apply('footer', ''),
            'sidebarExtra' => $this->hooks->apply('sidebar', ''),
            'robots' => null,
            'preview' => false,
        ];

        return new Response($status, $this->latte->renderToString("$template.latte", $params), ['Content-Type' => self::HTML]);
    }

    /**
     * @param list<Post> $posts
     * @return array<string, array{src: string, srcset: string, width: int, height: int}>
     */
    private function covers(array $posts): array
    {
        $covers = [];
        foreach ($posts as $post) {
            $info = $post->image === '' ? null : $this->media->info($post->image);
            $info !== null && $covers[$post->slug] = $info;
        }

        return $covers;
    }

    /** @return array{recent: list<Post>, categories: list<array{name: string, slug: string, count: int}>, tags: list<array{name: string, slug: string, count: int}>, years: array<int, int>} */
    private function sidebar(): array
    {
        $posts = $this->posts->all();
        $tags = [];
        $categories = [];
        $years = [];
        foreach ($posts as $post) {
            if ($post->category !== '') {
                $slug = Slug::make($post->category);
                $categories[$slug] = ['name' => $categories[$slug]['name'] ?? $post->category, 'slug' => $slug, 'count' => ($categories[$slug]['count'] ?? 0) + 1];
            }
            $year = (int) $post->date->format('Y');
            $years[$year] = ($years[$year] ?? 0) + 1;
            foreach ($post->tags as $name) {
                $slug = Slug::make($name);
                $tags[$slug] = ['name' => $tags[$slug]['name'] ?? $name, 'slug' => $slug, 'count' => ($tags[$slug]['count'] ?? 0) + 1];
            }
        }
        usort($tags, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));
        usort($categories, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return ['recent' => array_slice($posts, 0, 5), 'categories' => $categories, 'tags' => $tags, 'years' => $years, 'avatar' => $this->media->info($this->site['avatar'])];
    }

    private function pageCount(): int
    {
        return max(1, (int) ceil(count($this->posts->all()) / $this->site['per_page']));
    }

    /** Stylesheet-URL mit Inhalts-Hash zum Cache-Busting (nur wenn die gebaute Datei existiert). */
    private function cssUrl(): string
    {
        $assets = $this->site['assets'] ?? ['url' => '/assets/classic.css', 'file' => ''];
        $md5 = is_file($assets['file']) ? md5_file($assets['file']) : false;

        return $assets['url'] . ($md5 !== false ? '?v=' . substr($md5, 0, 8) : '');
    }
}
