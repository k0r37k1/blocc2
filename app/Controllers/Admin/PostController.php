<?php declare(strict_types=1);

namespace Blocc\Controllers\Admin;

use Blocc\Core\Request;
use Blocc\Core\Response;
use Blocc\Core\Slug;
use Blocc\Models\Post;

/** Beiträge: Liste, Editor, Vorschau, Kategorien und Tags. */
final class PostController extends Controller
{
    public function list(Request $r): Response
    {
        $all = $this->app->posts->every();
        $now = new \DateTimeImmutable('@' . $r->now);
        $q = trim($r->query['q'] ?? '');
        $status = in_array($r->query['status'] ?? '', ['published', 'draft', 'scheduled'], true) ? $r->query['status'] : '';
        $sort = in_array($r->query['sort'] ?? '', ['date-asc', 'title'], true) ? $r->query['sort'] : 'date-desc';
        $posts = array_values(array_filter($all, fn (Post $p) => ($q === '' || mb_stripos(implode(' ', [$p->title, $p->category, ...$p->tags]), $q) !== false)
            && match ($status) {
                'published' => !$p->draft && $p->date <= $now,
                'draft' => $p->draft,
                'scheduled' => !$p->draft && $p->date > $now,
                default => true,
            }));
        match ($sort) {
            'date-asc' => usort($posts, fn (Post $a, Post $b) => $a->date <=> $b->date),
            'title' => usort($posts, fn (Post $a, Post $b) => strnatcasecmp($a->title, $b->title)),
            default => null, // every() liefert schon neueste zuerst
        };
        $tab = fn (string $s): string => '/admin' . (($query = http_build_query(array_filter(['status' => $s, 'q' => $q, 'sort' => $sort === 'date-desc' ? '' : $sort]))) === '' ? '' : '?' . $query);
        $tabs = [
            '' => ['Alle', count($all), $tab('')],
            'published' => ['Veröffentlicht', count(array_filter($all, fn (Post $p) => !$p->draft && $p->date <= $now)), $tab('published')],
            'draft' => ['Entwürfe', count(array_filter($all, fn (Post $p) => $p->draft)), $tab('draft')],
            'scheduled' => ['Geplant', count(array_filter($all, fn (Post $p) => !$p->draft && $p->date > $now)), $tab('scheduled')],
        ];

        return $this->render('list', $r, ['broken' => [...$this->app->posts->errors(), ...$this->app->pages->errors()], 'tabs' => $tabs, 'posts' => $posts, 'total' => count($all), 'filter' => ['q' => $q, 'status' => $status, 'sort' => $sort], 'pageTitle' => 'Beiträge', 'now' => new \DateTimeImmutable('@' . $r->now)]);
    }

    public function create(Request $r): Response
    {
        return $this->form($r, ['edit' => false, 'slug' => '', 'title' => '', 'date' => date('Y-m-d\TH:i', $r->now), 'category' => '', 'image' => '', 'image_alt' => '', 'tags' => '', 'summary' => '', 'body' => '', 'draft' => false]);
    }

    public function edit(Request $r, string $slug): Response
    {
        $post = $this->app->posts->get($slug);
        if ($post === null) {
            return $this->message(404, 'Nicht gefunden', $r);
        }

        return $this->form($r, [
            'edit' => true,
            'original' => $post->slug,
            'slug' => $post->slug,
            'title' => $post->title,
            'date' => $post->date->format('Y-m-d\TH:i'),
            'category' => $post->category, 'image' => $post->image, 'image_alt' => $post->imageAlt, 'tags' => implode(', ', $post->tags),
            'summary' => $post->summary,
            'body' => $post->body,
            'draft' => $post->draft,
        ]);
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string> $errors
     */
    private function form(Request $r, array $values, array $errors = [], int $status = 200): Response
    {
        return $this->render('form', $r, ['v' => $values, 'errors' => $errors, 'categories' => $this->categories(), 'tagNames' => $this->tagNames(), 'mediaNames' => array_column($this->app->media->all(), 'name'), 'pageTitle' => $values['edit'] ? 'Beitrag bearbeiten' : 'Neuer Beitrag'], $status);
    }

    public function save(Request $r): Response
    {
        $in = $r->post;
        $edit = ($in['edit'] ?? '') === '1';
        $title = trim($in['title'] ?? '');
        $given = trim($in['slug'] ?? '');
        $slug = $edit || $given !== '' ? $given : Slug::make($title);
        // Beim Bearbeiten sagt „original“, unter welcher Adresse der Beitrag bisher liegt; weicht „slug“ davon ab, zieht er um.
        $original = $edit ? trim($in['original'] ?? $given) : '';
        $existing = $edit ? $this->app->posts->get($original) : null;
        if ($edit && $existing === null) {
            return $this->message(404, 'Nicht gefunden', $r);
        }

        $date = $this->parseDate($in['date'] ?? '');
        $errors = [];
        if ($title === '') {
            $errors[] = 'Titel fehlt.';
        }
        if ($date === null) {
            $errors[] = 'Datum ungültig.';
        }
        if (preg_match('/^[a-z0-9-]+$/', $slug) !== 1) {
            $errors[] = 'URL-Slug ungültig – erlaubt sind nur a–z, 0–9 und Bindestrich.';
        } elseif ((!$edit || $slug !== $original) && ($this->app->posts->exists($slug) || $this->app->pages->exists($slug) || !in_array($this->app->posts->findByAlias($slug)?->slug, [null, $original], true))) {
            $errors[] = 'Dieser URL-Slug ist schon vergeben.';
        }

        $values = [
            'edit' => $edit, 'original' => $original, 'slug' => $slug, 'title' => $title, 'date' => $in['date'] ?? '', 'category' => trim($in['category'] ?? ''), 'image' => trim($in['image'] ?? ''), 'image_alt' => trim($in['image_alt'] ?? ''), 'tags' => $in['tags'] ?? '',
            'summary' => trim($in['summary'] ?? ''), 'body' => $in['body'] ?? '', 'draft' => isset($in['draft']),
        ];
        $upload = $r->files['image_file'] ?? null;
        if ($upload === null && $values['image'] !== '' && !$this->app->media->exists($values['image'])) {
            $errors[] = 'Das gewählte Beitragsbild gibt es nicht mehr.';
        }
        if (($upload !== null || $values['image'] !== '') && $values['image_alt'] === '') {
            $errors[] = 'Bitte einen Alt-Text für das Beitragsbild angeben (beschreibt das Bild für Screenreader und Suchmaschinen).';
        }
        if ($errors !== [] || $date === null) {
            return $this->form($r, $values, $errors, 422);
        }
        if ($upload !== null) {
            try {
                $values['image'] = $this->app->media->store($upload['tmp_name'], $upload['name']);
            } catch (\InvalidArgumentException $e) {
                return $this->form($r, $values, [$e->getMessage()], 422);
            }
        }
        $values['image'] === '' && $values['image_alt'] = '';

        $tags = $this->parseTags($values['tags']);
        $body = (string) preg_replace('/\r\n?/', "\n", $values['body']);
        $changed = $existing !== null && !$existing->draft && (
            $existing->title !== $title || $existing->summary !== $values['summary'] || $existing->tags !== $tags || $existing->category !== $values['category']
            || rtrim($existing->body, "\n") !== rtrim($body, "\n")
        );
        $updated = $changed ? new \DateTimeImmutable('@' . $r->now) : $existing?->updated;

        // Zieht der Beitrag um, bleibt die alte Adresse als Alias (301 auf die neue) und der alte Ordner verschwindet.
        $moved = $edit && $slug !== $original;
        $aliases = array_values(array_diff([...($existing->aliases ?? []), ...($moved ? [$original] : [])], [$slug]));
        $saved = new Post($slug, $title, $date, $updated?->setTimezone(new \DateTimeZone(date_default_timezone_get())), $tags, $values['summary'], $values['draft'], $body, $values['category'], $values['image'], $values['image_alt'], $aliases);
        $this->app->posts->save($saved);
        $moved && $this->app->posts->delete($original);
        $moved && $this->app->hooks->emit('post_deleted', $original);
        $this->app->hooks->emit('post_saved', $saved);
        $this->invalidateCache();

        return $this->redirect("/admin/edit/$slug?saved=1");
    }

    /** Kopie als Entwurf unter einer freien Adresse („x-kopie“, „x-kopie-2“ …); Alias und Änderungsdatum werden nicht mitkopiert. */
    public function duplicate(Request $r, string $slug): Response
    {
        $post = $this->app->posts->get($slug);
        if ($post === null) {
            return $this->message(404, 'Nicht gefunden', $r);
        }
        $copy = "$slug-kopie";
        for ($n = 2; $this->app->posts->exists($copy) || $this->app->pages->exists($copy) || $this->app->posts->findByAlias($copy) !== null; $n++) {
            $copy = "$slug-kopie-$n";
        }
        $this->app->posts->save($post->with(slug: $copy, title: $post->title . ' (Kopie)', draft: true, updated: null, aliases: []));
        $this->invalidateCache();

        return $this->redirect("/admin/edit/$copy");
    }

    public function deletePost(Request $r, string $slug): Response
    {
        $post = $this->app->posts->get($slug);
        if ($post === null) {
            return $this->message(404, 'Nicht gefunden', $r);
        }
        if ($r->method !== 'POST') {
            return $this->confirmDelete($r, 'Beitrag', $post->title, "/admin/delete/$slug", "/admin/edit/$slug");
        }
        $this->app->posts->delete($slug);
        $this->app->hooks->emit('post_deleted', $slug);
        $this->invalidateCache();

        return $this->redirect('/admin');
    }

    /** Vorschau für den Editor: derselbe Markdown-Weg wie auf der öffentlichen Seite, nur das Fragment. */
    public function preview(Request $r): Response
    {

        return new Response(200, $this->app->markdown->render($r->post['body'] ?? ''), ['Content-Type' => self::HTML]);
    }

    /** @param list<string> $errors */
    public function taxonomyPage(Request $r, array $errors = [], int $status = 200): Response
    {
        $categories = [];
        $tags = [];
        foreach ($this->app->posts->every() as $post) {
            $post->category === '' || $categories[Slug::make($post->category)] = ['slug' => Slug::make($post->category), 'name' => $categories[Slug::make($post->category)]['name'] ?? $post->category, 'count' => ($categories[Slug::make($post->category)]['count'] ?? 0) + 1];
            foreach ($post->tags as $tag) {
                $tags[Slug::make($tag)] = ['slug' => Slug::make($tag), 'name' => $tags[Slug::make($tag)]['name'] ?? $tag, 'count' => ($tags[Slug::make($tag)]['count'] ?? 0) + 1];
            }
        }
        $byName = static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']);
        usort($categories, $byName);
        usort($tags, $byName);

        return $this->render('taxonomy', $r, [
            'categories' => $categories,
            'tags' => $tags,
            'errors' => $errors,
            'saved' => $errors === [] && ($r->query['saved'] ?? '') === '1',
            'pageTitle' => 'Kategorien und Tags',
        ], $status);
    }

    public function renameTaxonomy(Request $r): Response
    {
        $kind = $r->post['kind'] ?? '';
        $from = trim($r->post['from'] ?? '');
        $to = trim($r->post['to'] ?? '');
        if (!in_array($kind, ['category', 'tag'], true) || $from === '') {
            return $this->taxonomyPage($r, ['Ungültige Angabe.'], 422);
        }
        if (mb_strlen($to) > 80 || str_contains($to, ',') && $kind === 'tag') {
            return $this->taxonomyPage($r, ['Der neue Name darf höchstens 80 Zeichen haben und bei Tags kein Komma enthalten.'], 422);
        }
        $kind === 'category' ? $this->app->posts->renameCategory($from, $to) : $this->app->posts->renameTag($from, $to);
        $this->invalidateCache();

        return $this->redirect('/admin/taxonomy?saved=1');
    }

    /** @return list<string> bereits vergebene Tags (Vorschläge im Formular) */
    private function tagNames(): array
    {
        $names = [];
        foreach ($this->app->posts->every() as $post) {
            foreach ($post->tags as $tag) {
                $names[Slug::make($tag)] ??= $tag;
            }
        }
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names;
    }

    /** @return list<string> bereits vergebene Kategorien (Vorschläge im Formular) */
    private function categories(): array
    {
        $names = [];
        foreach ($this->app->posts->every() as $post) {
            if ($post->category !== '') {
                $names[Slug::make($post->category)] ??= $post->category;
            }
        }
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names;
    }

    private function parseDate(string $value): ?\DateTimeImmutable
    {
        $value = str_replace('T', ' ', trim($value));
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $value);

        return $date !== false && $date->format('Y-m-d H:i') === $value ? $date : null;
    }

    /** @return list<string> */
    private function parseTags(string $input): array
    {
        $tags = [];
        foreach (explode(',', $input) as $tag) {
            $tag = trim($tag);
            if ($tag !== '' && !isset($tags[mb_strtolower($tag)])) {
                $tags[mb_strtolower($tag)] = $tag;
            }
        }

        return array_values($tags);
    }

    /** Entwurf oder geplanter Beitrag so, wie er öffentlich aussähe. */
    public function draft(Request $r, string $slug): Response
    {
        return ($this->app->preview !== null ? ($this->app->preview)($slug) : null) ?? $this->message(404, 'Nicht gefunden', $r);
    }
}
