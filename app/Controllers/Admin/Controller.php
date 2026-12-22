<?php

declare(strict_types=1);

namespace Blocc\Controllers\Admin;

use Blocc\Core\Csrf;
use Blocc\Core\Request;
use Blocc\Core\Response;

/** Gemeinsames aller Dashboard-Controller: Templates rendern, umleiten, Mails, Cache. */
abstract class Controller
{
    protected const HTML = 'text/html; charset=utf-8';

    /** @param string $nonce CSP-Nonce dieser Anfrage für zur Laufzeit angelegte Stile (Editor) */
    public function __construct(protected readonly Context $app, protected string $nonce = '') {}

    protected function redirect(string $to): Response
    {
        return new Response(302, '', ['Location' => $to]);
    }

    protected function message(int $status, string $text, Request $r): Response
    {
        return $this->render('message', $r, ['text' => $text, 'pageTitle' => $text], $status);
    }

    /** @param list<string> $blockers wer das Löschen verhindert; mit Einträgen gibt es keinen Löschknopf */
    protected function confirmDelete(Request $r, string $kind, string $title, string $action, string $back, array $blockers = [], int $status = 200): Response
    {
        return $this->render('delete', $r, [
            'kind' => $kind, 'title' => $title, 'action' => $action, 'back' => $back, 'blockers' => $blockers, 'pageTitle' => "$kind löschen",
        ], $status);
    }

    /**
     * Mail an die hinterlegte Adresse des Betreibers.
     *
     * @param array{host: string, port: int, user: string, password: string, from: string}|null $smtp noch nicht gespeichertes Postfach ausprobieren
     * @return string|null Fehlertext, null = verschickt
     */
    protected function sendMail(string $subject, string $text, ?array $smtp = null): ?string
    {
        return $this->app->mail === null ? 'Kein Mailversand eingerichtet.' : ($this->app->mail)($this->app->auth->identity()['email'], $subject, $text, $smtp);
    }

    /** Code aus der App oder, falls ausgefüllt, ein Ersatzcode. */
    protected function secondFactor(Request $r): string
    {
        $recovery = trim($r->post['recovery'] ?? '');

        return $recovery !== '' ? $recovery : str_replace(' ', '', $r->post['code'] ?? '');
    }

    /** Seiten-Cache leeren und merken, wann ein geplanter Beitrag ihn erneut ungültig macht. */
    protected function invalidateCache(): void
    {
        $this->app->cache->clear();
        $this->app->cache->expireAt($this->app->posts->nextScheduled()?->getTimestamp());
    }

    /** @return list<array{name: string, src: string}> Bilder, die der Editor zum Einfügen anbietet */
    private function editorMedia(): array
    {
        $list = [];
        foreach ($this->app->media->all() as $m) {
            $info = $this->app->media->info($m['name']);
            $info !== null && $list[] = ['name' => $m['name'], 'src' => $info['src']];
        }

        return $list;
    }

    /** Welcher Menüpunkt zur Adresse gehört (für aria-current). */
    private function navSection(string $path): string
    {
        return match (true) {
            $path === '/admin/new' => 'new',
            str_starts_with($path, '/admin/pages') => 'pages',
            str_starts_with($path, '/admin/media') => 'media',
            str_starts_with($path, '/admin/taxonomy') => 'taxonomy',
            $path === '/admin/code' => 'code',
            $path === '/admin/profile' => 'profile',
            $path === '/admin/settings' => 'settings',
            $path === '/admin/setup', $path === '/admin/password', $path === '/admin/identity', $path === '/admin/mail', $path === '/admin/confirm', $path === '/admin/totp' => 'setup',
            default => 'posts',
        };
    }

    /** @param array<string, mixed> $params */
    protected function render(string $template, Request $r, array $params, int $status = 200): Response
    {
        $params += [
            'site' => $this->app->site,
            'cssUrl' => $this->app->cssUrl,
            'nonce' => $this->nonce,
            'editorMedia' => in_array($template, ['form', 'page-form'], true) ? json_encode($this->editorMedia(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) : '[]',
            'navCurrent' => $this->navSection($r->path),
            'saved' => ($r->query['saved'] ?? '') === '1',
            'csrf' => Csrf::token($r->session->data),
            'loggedIn' => ($r->session->data['admin'] ?? false) === true,
        ];

        return new Response($status, $this->app->latte->renderToString("$template.latte", $params), ['Content-Type' => self::HTML]);
    }
}
