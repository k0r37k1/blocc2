<?php

declare(strict_types=1);

namespace Blocc\Controllers\Admin;

use Blocc\Core\Request;
use Blocc\Core\Response;
use Blocc\Models\Integrity;
use Blocc\Models\Security;

/** Seite „Sicherheit“: Zustand, auffällige Dateien, Fehler und Protokoll. */
final class SecurityController extends Controller
{
    private const MAX_FILES = 50;

    /** @param array<string> $errors */
    public function page(Request $r, array $errors = [], int $status = 200): Response
    {
        $security = $this->app->security;
        if ($security === null) {
            return $this->message(404, 'Nicht gefunden', $r);
        }
        $findings = $security->findings();
        $own = array_filter($findings, fn(array $f): bool => $f['path'] !== Integrity::LIST); // die Liste selbst lässt sich nicht bestätigen

        return $this->render('security', $r, [
            'errors' => $errors,
            'development' => $this->app->update?->isDevelopment() ?? true,
            'total' => count($findings),
            'mails' => isset($errors['mail_password']) ? ['errors' => isset($r->post['errors']), 'digest' => isset($r->post['digest'])] : $security->mails(),
            'list' => Integrity::LIST,
            'ids' => array_column($own, 'id'),
            'findings' => array_map(fn(array $f): array => $f + ['diff' => $f['status'] === 'changed' && $f['program'] ? $security->integrity->diff($f['path']) : []], array_slice($findings, 0, self::MAX_FILES)),
            'problems' => array_map(fn(array $e): array => $e + ['code' => $security->errors->code($e['file'], $e['line'])], $security->errors->all()),
            'events' => $security->events(),
            'blocked' => $security->blocked($r->now),
            'probes' => $security->probes(),
            'probeText' => Security::PROBE,
            'php' => PHP_VERSION,
            'phpOutdated' => Security::phpOutdated(),
            'totp' => $this->app->auth->totpEnabled(),
            'https' => str_starts_with($this->app->site['url'], 'https://'),
            'pageTitle' => 'Sicherheit',
        ], $status);
    }

    public function act(Request $r): Response
    {
        $security = $this->app->security;
        if ($security === null) {
            return $this->message(404, 'Nicht gefunden', $r);
        }
        [$do, $id] = explode(':', $r->post['do'] ?? '', 2) + ['', '']; // „confirm:<id>“: ein Formular mit einem Passwort für viele Knöpfe
        $field = ['confirm' => 'password', 'restore' => 'password', 'quarantine' => 'password', 'mails' => 'mail_password'][$do] ?? null;
        $error = $field === null ? null : $this->app->auth->checkPassword($r->post[$field] ?? '', $this->counter($r), $r->now);
        if ($error !== null) {
            return $this->page($r, [$field => $error], 422);
        }
        try {
            match ($do) {
                'confirm' => $security->integrity->confirm(explode(',', $id)),
                'restore' => $security->integrity->restore($id),
                'quarantine' => $security->integrity->quarantine($id),
                'resolve' => $security->errors->resolve($id),
                'mails' => $security->setMails(isset($r->post['errors']), isset($r->post['digest'])),
                'unblock' => $security->unblock(),
                default => throw new \InvalidArgumentException('Unbekannte Aktion.'),
            };
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $this->page($r, [$e->getMessage()], 422);
        }

        return $this->redirect('/admin/security?saved=1');
    }
}
