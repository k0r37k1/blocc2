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

    /** @param list<string> $errors */
    public function page(Request $r, array $errors = [], int $status = 200): Response
    {
        $security = $this->app->security;
        if ($security === null) {
            return $this->message(404, 'Nicht gefunden', $r);
        }
        $findings = $security->findings();

        return $this->render('security', $r, [
            'errors' => $errors,
            'development' => $this->app->update?->isDevelopment() ?? true,
            'total' => count($findings),
            'list' => Integrity::LIST,
            'ids' => implode(',', array_column($findings, 'id')),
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
        $id = $r->post['id'] ?? '';
        try {
            match ($r->post['do'] ?? '') {
                'confirm' => $security->integrity->confirm(explode(',', $id)),
                'restore' => $security->integrity->restore($id),
                'quarantine' => $security->integrity->quarantine($id),
                'resolve' => $security->errors->resolve($id),
                'unblock' => $security->unblock(),
                default => throw new \InvalidArgumentException('Unbekannte Aktion.'),
            };
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $this->page($r, [$e->getMessage()], 422);
        }

        return $this->redirect('/admin/security?saved=1');
    }
}
