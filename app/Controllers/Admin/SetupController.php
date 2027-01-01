<?php

declare(strict_types=1);

namespace Blocc\Controllers\Admin;

use Blocc\Core\Csrf;
use Blocc\Core\Request;
use Blocc\Core\Response;
use Blocc\Core\Upload;

/** Die Technik: Mailversand, Backup und Update. */
final class SetupController extends Controller
{
    /** @param array<string, string> $errors */
    public function setupPage(Request $r, array $errors = [], int $status = 200): Response
    {
        return $this->render('setup', $r, [
            'errors' => $errors,
            'totp' => $this->app->auth->totpEnabled(),
            'mailHost' => $this->app->mailbox?->get()['host'] ?? null,
            'checked' => $errors === [] && ($r->query['checked'] ?? '') === '1',
            'updated' => $errors === [] && ($r->query['updated'] ?? '') === '1',
            'version' => $this->app->update?->version() ?? '?',
            'development' => $this->app->update?->isDevelopment() ?? true,
            'unwritable' => $this->app->update?->unwritable() ?? [],
            'restored' => $errors === [] && isset($r->query['restored']) ? (int) $r->query['restored'] : null,
            'pageTitle' => 'Setup',
        ], $status);
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     */
    public function mailPage(Request $r, array $values = [], array $errors = [], int $status = 200): Response
    {
        $stored = $this->app->mailbox?->get();

        return $this->render('mail', $r, [
            'v' => $values + ['host' => $stored['host'] ?? '', 'port' => (string) ($stored['port'] ?? 587), 'user' => $stored['user'] ?? '', 'from' => $stored['from'] ?? ''],
            'active' => $stored !== null,
            'email' => $this->app->auth->identity()['email'],
            'totp' => $this->app->auth->totpEnabled(),
            'errors' => $errors,
            'pageTitle' => 'Mailversand',
        ], $status);
    }

    /** Gespeichert wird ein Postfach erst, wenn die Testmail durchgeht. Passwort und zweiter Faktor, weil darüber die Bestätigungs-Codes laufen. */
    public function saveMail(Request $r): Response
    {
        if ($this->app->mailbox === null) {
            return $this->message(404, 'Nicht gefunden', $r);
        }
        $input = array_intersect_key($r->post, ['host' => 1, 'port' => 1, 'user' => 1, 'from' => 1]);
        $off = isset($r->post['off']);
        [$values, $errors] = $off ? [null, []] : $this->app->mailbox->check($input + ['password' => $r->post['password'] ?? '']);
        if ($errors !== []) {
            return $this->mailPage($r, $input, $errors, 422);
        }
        $error = $this->app->auth->checkPassword($r->post['current'] ?? '', $this->counter($r), $r->now, $this->secondFactor($r));
        if ($error !== null) {
            return $this->mailPage($r, $input, ['current' => $error], 422);
        }
        if ($values !== null) {
            $error = $this->sendMail('Testmail: ' . $this->app->site['title'], "Hallo,\n\nder Mailversand deines Blogs funktioniert. Diese Mail kam über {$values['host']}.", $values);
            if ($error !== null) {
                return $this->mailPage($r, $input, ['host' => "Die Testmail ging nicht durch, es wurde nichts gespeichert. Grund: $error"], 502);
            }
        }
        $this->app->mailbox->save($values);

        return $this->redirect('/admin/mail?saved=1');
    }

    public function modulesPage(Request $r): Response
    {
        return $this->render('modules', $r, ['modules' => $this->app->modules, 'pageTitle' => 'Module']);
    }

    /** Seite, die ein Modul selbst mitbringt (Hooks::addPage). */
    public function modulePage(Request $r, string $name): Response
    {
        try {
            $page = $this->app->hooks->page($name, $r, Csrf::token($r->session->data));
        } catch (\Throwable $e) {
            return $this->message(500, "Fehler im Modul „{$this->app->hooks->pages()[$name]['label']}“: {$e->getMessage()}", $r);
        }
        if ($page instanceof Response) {
            return $page;
        }

        return $page === null
            ? $this->message(404, 'Nicht gefunden', $r)
            : $this->render('module-page', $r, ['html' => $page, 'pageTitle' => $this->app->hooks->pages()[$name]['label']]);
    }

    /** @param array<string, string> $errors */
    public function exportPage(Request $r, array $errors = [], int $status = 200): Response
    {
        return $this->render('export', $r, ['errors' => $errors, 'totp' => $this->app->auth->totpEnabled(), 'pageTitle' => 'Backup herunterladen'], $status);
    }

    /** Das Backup enthält alles auf einmal: Passwort und zweiter Faktor, damit eine offene oder gestohlene Sitzung nicht reicht. */
    public function export(Request $r): Response
    {
        $error = $this->app->auth->checkPassword($r->post['password'] ?? '', $this->counter($r), $r->now, $this->secondFactor($r));
        if ($error !== null) {
            return $this->exportPage($r, ['password' => $error], 422);
        }
        try {
            $file = $this->app->backup->create();
        } catch (\RuntimeException $e) {
            return $this->exportPage($r, ['password' => $e->getMessage()], 500);
        }
        $this->app->security?->backupTaken($r->ip, $r->now);

        return new Response(200, '', [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="blog-backup-' . date('Ymd', $r->now) . '.zip"',
            'Content-Length' => (string) filesize($file),
        ], $file);
    }

    public function restore(Request $r): Response
    {
        $file = $r->files['backup'] ?? null;
        if (!isset($r->post['confirm'])) {
            return $this->setupPage($r, ['backup' => 'Bitte bestätigen, dass vorhandene Dateien überschrieben werden dürfen.'], 422);
        }
        if ($file === null) {
            return $this->setupPage($r, ['backup' => 'Bitte die ZIP-Datei des Backups auswählen.'], 422);
        }
        if ($file['tmp_name'] === '') {
            return $this->setupPage($r, ['backup' => Upload::failed()], 422);
        }
        $error = $this->app->auth->checkPassword($r->post['backup_password'] ?? '', $this->counter($r), $r->now);
        if ($error !== null) {
            return $this->setupPage($r, ['backup_password' => $error], 422);
        }
        try {
            $result = $this->app->backup->restore($file['tmp_name']);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $this->setupPage($r, ['backup' => $e->getMessage()], 422);
        }
        $this->app->security?->customCodeChanged();
        $this->invalidateCache();

        return $this->redirect('/admin/setup?restored=' . $result['restored']);
    }

    public function applyUpdate(Request $r): Response
    {
        $update = $this->app->update;
        if ($update === null) {
            return $this->message(404, 'Nicht gefunden', $r);
        }
        $development = $update->isDevelopment(); // dort wird nur geprüft, nichts ersetzt
        $file = $r->files['update'] ?? null;
        $error = $development ? null : $this->app->auth->checkPassword($r->post['password'] ?? '', $this->counter($r), $r->now);
        if ($error !== null) {
            return $this->setupPage($r, ['update' => $error], 422);
        }
        if ($file === null) {
            return $this->setupPage($r, ['update' => 'Bitte die Datei blocc2_update.zip auswählen (höchstens ' . ini_get('upload_max_filesize') . 'B).'], 422);
        }
        if ($file['tmp_name'] === '') {
            return $this->setupPage($r, ['update' => Upload::failed()], 422);
        }
        try {
            $development ? $update->check($file['tmp_name']) : $update->apply($file['tmp_name']);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $this->setupPage($r, ['update' => $e->getMessage()], 422);
        }

        return $this->redirect($development ? '/admin/setup?checked=1' : '/admin/setup?updated=1');
    }
}
