<?php

declare(strict_types=1);

namespace Blocc\Modules\Comments;

use Blocc\Core\Hooks;
use Blocc\Core\PageCache;
use Blocc\Core\Request;
use Blocc\Core\Response;
use Blocc\Models\LoginThrottle;
use Blocc\Models\Media;
use Blocc\Models\PostRepository;
use Blocc\Models\Settings;
use Blocc\Views\Templates;

/** Verbindet die Kommentare mit dem Blog: Liste und Formular unter dem Beitrag, Annahme, Moderation im Dashboard. */
final class CommentModule
{
    private const MAX_NAME = 50;
    private const MIN_TEXT = 3;
    private const MAX_TEXT = 2000;
    private const MAX_LINKS = 2;
    private const MAX_CONTACT = 200;
    /** shortcut: Das Dashboard zeigt nur so viele, offene zuerst; mit mehr Betrieb braucht es Blättern. */
    private const ADMIN_LIST = 200;

    private readonly CommentStore $store;

    public function __construct(private readonly string $root)
    {
        $this->store = new CommentStore($root . '/content/comments');
    }

    public function register(Hooks $hooks): void
    {
        $hooks->on('post_after', fn(string $html, string $slug): string => $html . $this->section($slug));
        $hooks->on('post_moved', $this->store->move(...));
        $hooks->on('post_deleted', $this->store->remove(...));
        $hooks->form('/comments', $this->submit(...));
        $hooks->route('/comments.js', fn(): Response => new Response(200, (string) file_get_contents(__DIR__ . '/comments.js'), ['Content-Type' => 'text/javascript; charset=utf-8']));
        $hooks->addPage('comments', 'Kommentare', 'message-square', $this->admin(...), $this->store->pending(...));
    }

    private function section(string $slug): string
    {
        $settings = $this->store->settings();
        if (!$settings['enabled']) {
            return '';
        }
        $tree = $this->store->tree($slug);

        return $this->render('liste', [
            'slug' => $slug,
            'tree' => $tree,
            'count' => array_sum(array_map(fn(array $t): int => count($t['replies']) + (isset($t['comment']['deleted']) ? 0 : 1), $tree)),
            'moderated' => $settings['moderated'],
            'avatar' => new Media($this->root . '/public/uploads')->info($this->site()['avatar']),
            'script' => '/comments.js?v=' . substr((string) md5_file(__DIR__ . '/comments.js'), 0, 8),
            'limits' => ['name' => self::MAX_NAME, 'min' => self::MIN_TEXT, 'max' => self::MAX_TEXT, 'contact' => self::MAX_CONTACT, 'edit' => CommentStore::EDIT_SECONDS],
        ]);
    }

    /** Formular eines Besuchers: neuer Kommentar, Änderung oder Löschen des eigenen. */
    private function submit(Request $r): Response
    {
        ['enabled' => $enabled, 'moderated' => $moderated] = $this->store->settings();
        $slug = $r->post['slug'] ?? '';
        if (!$enabled || preg_match('/^[a-z0-9-]+\z/', $slug) !== 1 || $this->posts()->find($slug) === null) {
            return $this->answer($r, 404, 'Hier sind keine Kommentare möglich.');
        }
        $do = $r->post['do'] ?? '';
        $id = $r->post['id'] ?? '';
        if (in_array($do, ['edit', 'delete'], true) && !$this->store->owns($slug, $id, $r->post['token'] ?? '', $r->now)) {
            return $this->answer($r, 403, 'Eigene Kommentare lassen sich nur eine Stunde lang ändern oder löschen.');
        }
        if ($do === 'delete') {
            $this->store->delete($slug, $id);
            $this->clearCache();

            return $this->answer($r, 200, 'Kommentar gelöscht.', ['visible' => true]);
        }

        $name = trim($this->clean($r->post['name'] ?? ''));
        $text = trim($this->clean($r->post['text'] ?? ''));
        $email = trim($this->clean($r->post['email'] ?? ''));
        $website = trim($this->clean($r->post['website'] ?? ''));
        $website === '' || str_contains($website, ':') || $website = "https://$website";
        $error = match (true) {
            $do !== 'edit' && ($name === '' || mb_strlen($name) > self::MAX_NAME) => sprintf('Bitte gib einen Namen mit höchstens %d Zeichen an.', self::MAX_NAME),
            $email !== '' && (strlen($email) > self::MAX_CONTACT || filter_var($email, FILTER_VALIDATE_EMAIL) === false) => 'Die E-Mail-Adresse stimmt so nicht.',
            $website !== '' && (strlen($website) > self::MAX_CONTACT || preg_match('#^https?://[^\s/@]+\.[^\s/@]+(/\S*)?\z#i', $website) !== 1) => 'Die Adresse der Website stimmt so nicht. Beispiel: https://example.org',
            mb_strlen($text) < self::MIN_TEXT || mb_strlen($text) > self::MAX_TEXT => sprintf('Dein Kommentar braucht zwischen %d und %d Zeichen.', self::MIN_TEXT, self::MAX_TEXT),
            preg_match_all('#https?://#i', $text) > self::MAX_LINKS => sprintf('Höchstens %d Links pro Kommentar.', self::MAX_LINKS),
            default => null,
        };
        if ($error !== null) {
            return $this->answer($r, 422, $error);
        }
        $thanks = $moderated ? 'Danke! Dein Kommentar erscheint nach Freigabe.' : 'Danke! Dein Kommentar ist online.';
        if ($do === 'edit') {
            $this->store->edit($slug, $id, $text, !$moderated); // sonst ließe sich ein freigegebener Kommentar nachträglich in Werbung verwandeln
            $this->clearCache();

            return $this->answer($r, 200, $thanks, ['visible' => !$moderated, 'id' => $id]);
        }
        if (($r->post['fax'] ?? '') !== '') { // für Menschen unsichtbares Feld: Der Bot soll glauben, es habe geklappt
            return $this->answer($r, 200, $thanks, ['visible' => false]);
        }
        $throttle = new LoginThrottle($this->root . '/storage/comments-throttle.json', 3, 600);
        if ($throttle->isBlocked($r->ip, $r->now)) {
            return $this->answer($r, 429, 'Das waren viele Kommentare in kurzer Zeit. Bitte warte zehn Minuten.');
        }
        $throttle->recordFailure($r->ip, $r->now);
        $new = $this->store->add($slug, $name, $text, $r->post['parent'] ?? '', !$moderated, false, $r->now, array_filter(['email' => $email, 'website' => $website]));
        $moderated || $this->clearCache();

        return $this->answer($r, 200, $thanks, ['visible' => !$moderated] + $new);
    }

    /** @param array{visible?: bool, id?: string, token?: string} $data */
    private function answer(Request $r, int $status, string $message, array $data = []): Response
    {
        if (($r->post['json'] ?? '') === '1') {
            return new Response($status, json_encode(['message' => $message] + $data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store']);
        }

        // Ohne Skript: zurück zum Beitrag; bei Fehlern bleibt der Text über „Zurück“ erhalten.
        return $status === 200
            ? new Response(303, '', ['Location' => "/blog/{$r->post['slug']}#" . (($data['visible'] ?? false) && isset($data['id']) ? "comment-{$data['id']}" : 'kommentar-gesendet')])
            : new Response($status, "$message\n\nMit „Zurück“ im Browser kommst du wieder zu deinem Text.", ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    private function admin(Request $r, string $csrf): string|Response
    {
        if ($r->method !== 'POST') {
            $posts = $this->posts();

            return $this->render('admin', [
                'csrf' => $csrf,
                'settings' => $this->store->settings(),
                'rows' => array_map(fn(array $row): array => $row + ['title' => $posts->get($row['slug'])->title ?? $row['slug']], array_slice($this->store->every(), 0, self::ADMIN_LIST)),
                'max' => self::MAX_TEXT,
            ]);
        }
        $slug = $r->post['slug'] ?? '';
        $id = $r->post['id'] ?? '';
        $text = trim($this->clean($r->post['text'] ?? ''));
        match ($r->post['do'] ?? '') {
            'settings' => $this->store->saveSettings(isset($r->post['enabled']), isset($r->post['moderated'])),
            'approve' => $this->store->approve($slug, $id),
            'delete' => $this->store->delete($slug, $id),
            'reply' => $text === '' || $this->store->add($slug, $this->site()['author'] ?: $this->site()['title'], $text, $id, true, true, $r->now),
            default => null,
        };
        $this->clearCache();

        return new Response(302, '', ['Location' => '/admin/modules/comments?saved=1']);
    }

    /** Ohne Steuerzeichen und Zeichen, die die Schreibrichtung umkehren; kaputtes UTF-8 wird zu leerem Text und damit abgelehnt. */
    private function clean(string $text): string
    {
        return (string) preg_replace('/(?![\n\t])[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text);
    }

    private function clearCache(): void
    {
        new PageCache($this->root . '/storage/cache/pages')->clear();
    }

    private function posts(): PostRepository
    {
        return new PostRepository($this->root . '/content/posts');
    }

    /** @return array{title: string, author: string, avatar: string, ...} */
    private function site(): array
    {
        $local = $this->root . '/config/local.php';
        /** @var array{title: string, tagline: string, per_page: int} $config */
        $config = array_replace(require $this->root . '/config/site.php', is_file($local) ? require $local : []);

        return new Settings($this->root . '/content/settings.json', $config)->all();
    }

    /** @param array<string, mixed> $params */
    private function render(string $template, array $params): string
    {
        return Templates::engine(__DIR__, $this->root . '/storage/cache/modul-comments', autoRefresh: true)->renderToString("$template.latte", $params);
    }
}
