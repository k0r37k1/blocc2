<?php

declare(strict_types=1);

namespace Blocc\Controllers;

use Blocc\Controllers\Admin\AccountController;
use Blocc\Controllers\Admin\Controller;
use Blocc\Controllers\Admin\MediaController;
use Blocc\Controllers\Admin\PageController;
use Blocc\Controllers\Admin\PostController;
use Blocc\Controllers\Admin\SecurityController;
use Blocc\Controllers\Admin\SettingsController;
use Blocc\Controllers\Admin\SetupController;
use Blocc\Core\Csrf;
use Blocc\Core\Request;
use Blocc\Core\Response;
use Blocc\Core\Upload;

/** Eingang zum Dashboard: prüft Login und CSRF an einer Stelle und reicht die Anfrage an den zuständigen Controller weiter. Alle Antworten no-store und noindex. */
final class AdminController extends Controller
{
    /**
     * Adresse => Methode => [Controller, Aktion]; * steht für einen Slug, den die Aktion als zweites Argument bekommt.
     *
     * @var array<string, array<string, array{class-string<Controller>, string}>>
     */
    public const ROUTES = [
        '/admin/login' => ['GET' => [AccountController::class, 'loginForm'], 'POST' => [AccountController::class, 'login']],
        '/admin/forgot' => ['GET' => [AccountController::class, 'forgotPage'], 'POST' => [AccountController::class, 'requestReset']],
        '/admin/reset' => ['GET' => [AccountController::class, 'resetPage'], 'POST' => [AccountController::class, 'resetPassword']],
        '/admin/start' => ['GET' => [AccountController::class, 'startPage'], 'POST' => [AccountController::class, 'saveStart']],
        '/admin/logout' => ['POST' => [AccountController::class, 'logout']],
        '/admin/password' => ['GET' => [AccountController::class, 'passwordPage'], 'POST' => [AccountController::class, 'changePassword']],
        '/admin/identity' => ['GET' => [AccountController::class, 'identityPage'], 'POST' => [AccountController::class, 'changeIdentity']],
        '/admin/confirm' => ['GET' => [AccountController::class, 'confirmPage'], 'POST' => [AccountController::class, 'confirmChange']],
        '/admin/totp' => ['GET' => [AccountController::class, 'totpPage'], 'POST' => [AccountController::class, 'saveTotp']],

        '/admin' => ['GET' => [PostController::class, 'list']],
        '/admin/new' => ['GET' => [PostController::class, 'create']],
        '/admin/edit/*' => ['GET' => [PostController::class, 'edit']],
        '/admin/save' => ['POST' => [PostController::class, 'save']],
        '/admin/duplicate/*' => ['POST' => [PostController::class, 'duplicate']],
        '/admin/delete/*' => ['GET' => [PostController::class, 'deletePost'], 'POST' => [PostController::class, 'deletePost']],
        '/admin/preview' => ['POST' => [PostController::class, 'preview']],
        '/admin/vorschau/*' => ['GET' => [PostController::class, 'draft']],
        '/admin/taxonomy' => ['GET' => [PostController::class, 'taxonomyPage']],
        '/admin/taxonomy/rename' => ['POST' => [PostController::class, 'renameTaxonomy']],

        '/admin/pages' => ['GET' => [PageController::class, 'index']],
        '/admin/pages/new' => ['GET' => [PageController::class, 'create']],
        '/admin/pages/edit/*' => ['GET' => [PageController::class, 'editPage']],
        '/admin/pages/save' => ['POST' => [PageController::class, 'savePage']],
        '/admin/pages/delete/*' => ['GET' => [PageController::class, 'deletePage'], 'POST' => [PageController::class, 'deletePage']],

        '/admin/media' => ['GET' => [MediaController::class, 'mediaPage']],
        '/admin/media/upload' => ['POST' => [MediaController::class, 'uploadMedia']],
        '/admin/media/delete/*' => ['GET' => [MediaController::class, 'deleteImage'], 'POST' => [MediaController::class, 'deleteImage']],

        '/admin/settings' => ['GET' => [SettingsController::class, 'settingsPage'], 'POST' => [SettingsController::class, 'saveSettings']],
        '/admin/profile' => ['GET' => [SettingsController::class, 'profilePage'], 'POST' => [SettingsController::class, 'saveProfile']],
        '/admin/code' => ['GET' => [SettingsController::class, 'codePage'], 'POST' => [SettingsController::class, 'saveCode']],

        '/admin/modules' => ['GET' => [SetupController::class, 'modulesPage']],
        '/admin/modules/*' => ['GET' => [SetupController::class, 'modulePage'], 'POST' => [SetupController::class, 'modulePage']],
        '/admin/setup' => ['GET' => [SetupController::class, 'setupPage']],
        '/admin/mail' => ['GET' => [SetupController::class, 'mailPage'], 'POST' => [SetupController::class, 'saveMail']],
        '/admin/security' => ['GET' => [SecurityController::class, 'page'], 'POST' => [SecurityController::class, 'act']],
        '/admin/export' => ['GET' => [SetupController::class, 'exportPage'], 'POST' => [SetupController::class, 'export']],
        '/admin/restore' => ['POST' => [SetupController::class, 'restore']],
        '/admin/update' => ['POST' => [SetupController::class, 'applyUpdate']],
    ];
    private const WITHOUT_LOGIN = ['/admin/login', '/admin/forgot', '/admin/reset'];
    private const IDLE_SECONDS = 1800;
    private const ABSOLUTE_SECONDS = 28800;

    /** @param string $nonce CSP-Nonce dieser Anfrage für zur Laufzeit angelegte Stile (Editor) */
    public function handle(Request $r, string $nonce = ''): Response
    {
        $this->nonce = $nonce;
        $res = $r->cut ? $this->message(413, Upload::failed(), $r) : $this->dispatch($r);

        return new Response($res->status, $res->body, $res->headers + ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex, nofollow'], $res->file);
    }

    private function dispatch(Request $r): Response
    {
        if (!$this->app->authRequired) {
            // Nur für die lokale Entwicklung (index.php erlaubt das ausschließlich für localhost); CSRF bleibt aktiv.
            $r->session->data = ['admin' => true, 'since' => $r->now, 'seen' => $r->now, 'stamp' => $this->app->auth->stamp()] + $r->session->data;
        }
        if ($r->path === '/admin/login' && $r->method === 'GET' && $this->active($r)) {
            return $this->redirect('/admin');
        }
        if (!in_array($r->path, self::WITHOUT_LOGIN, true)) {
            if (!$this->active($r)) {
                // Wer etwas abschicken wollte, muss erfahren, dass es nicht ankam.
                return $this->redirect($r->method === 'POST' && $r->path !== '/admin/logout' ? '/admin/login?expired=1' : '/admin/login');
            }
            // Mit dem Auslieferungs-Login geht es nur zum Festlegen des eigenen.
            if ($this->app->authRequired && $this->app->auth->isDefault() && !in_array($r->path, ['/admin/start', '/admin/logout'], true)) {
                return $this->redirect('/admin/start');
            }
        }

        $slug = [];
        $route = self::ROUTES[$r->path] ?? null;
        if ($route === null && preg_match('#^(/admin/.+)/([a-z0-9-]+)\z#', $r->path, $m) === 1) {
            $route = self::ROUTES["$m[1]/*"] ?? null;
            $slug = [$m[2]];
        }
        if ($route === null) {
            return $this->message(404, 'Nicht gefunden', $r);
        }
        if (!isset($route[$r->method])) {
            return $this->message(405, 'Methode nicht erlaubt', $r);
        }
        if ($r->method === 'POST' && !Csrf::valid($r->session->data, $r->post['csrf'] ?? null)) {
            return $this->message(403, 'Ungültige Anfrage', $r);
        }
        [$controller, $action] = $route[$r->method];
        /** @var callable(Request, string...): Response $run */
        $run = [new $controller($this->app, $this->nonce), $action];

        return $run($r, ...$slug);
    }

    private function active(Request $r): bool
    {
        $s = &$r->session->data;
        if (($s['admin'] ?? false) !== true) {
            return false;
        }
        $seen = is_int($s['seen'] ?? null) ? $s['seen'] : 0;
        $since = is_int($s['since'] ?? null) ? $s['since'] : 0;
        $stamp = is_string($s['stamp'] ?? null) ? $s['stamp'] : '';
        if ($r->now - $seen > self::IDLE_SECONDS || $r->now - $since > self::ABSOLUTE_SECONDS || !hash_equals($this->app->auth->stamp(), $stamp)) {
            unset($s['admin'], $s['seen'], $s['since'], $s['stamp'], $s['totp_new']);

            return false;
        }
        $s['seen'] = $r->now;

        return true;
    }
}
