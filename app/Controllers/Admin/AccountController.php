<?php

declare(strict_types=1);

namespace Blocc\Controllers\Admin;

use Blocc\Core\Request;
use Blocc\Core\Response;
use Blocc\Core\Totp;
use Blocc\Models\Login;
use Blocc\Views\Qr;

/** Zugang: Login, erster Start, Passwort, Benutzername, E-Mail und Zwei-Faktor-Authentifizierung. */
final class AccountController extends Controller
{
    private const NOT_YOU = 'Warst du das nicht? Dann hat jemand Zugriff auf dein Postfach oder dein Dashboard: Ändere beide Passwörter sofort.';
    private const MISMATCH = 'Die beiden neuen Passwörter stimmen nicht überein.';
    private const MAIL_FAILED = 'Die Mail konnte nicht verschickt werden, es wurde nichts geändert. Prüfe unter Setup den Mailversand.';

    public function loginForm(Request $r, int $status = 200, string $error = ''): Response
    {
        return $this->render('login', $r, ['error' => $error, 'first' => $this->app->auth->prepareStart(), 'needsCode' => $this->app->auth->totpEnabled() === true, 'reset' => ($r->query['reset'] ?? '') === '1', 'expired' => $status === 200 && ($r->query['expired'] ?? '') === '1', 'pageTitle' => 'Login'], $status);
    }

    public function login(Request $r): Response
    {
        $result = $this->app->auth->attempt($r->post['user'] ?? '', $r->post['password'] ?? '', $this->secondFactor($r), $this->counter($r), $r->now);
        if ($result === Login::Ok) {
            $this->app->security?->loggedIn($r->ip, $r->agent, $r->now);
        } elseif ($this->app->security?->decoy($r->post['user'] ?? '', $r->post['password'] ?? '', $r->ip, $r->now) === false) {
            $this->app->security->log($result === Login::Blocked ? 'login-blocked' : 'login-failed', '', $r->ip, $r->now); // nie das Eingetippte: Manche tippen ihr Passwort ins falsche Feld
        }

        return match ($result) {
            Login::Ok => $this->loggedIn($r),
            Login::Blocked => $this->loginForm($r, 429, 'Zu viele Versuche. Bitte später erneut versuchen.'),
            Login::Failed => $this->loginForm($r, 401, 'Login fehlgeschlagen.'),
        };
    }

    private function loggedIn(Request $r): Response
    {
        $r->session->data = ['admin' => true, 'since' => $r->now, 'seen' => $r->now, 'stamp' => $this->app->auth->stamp()];
        $r->session->regenerate = true;
        $r->session->device = $this->app->auth->newDevice();

        return $this->redirect('/admin');
    }

    public function logout(Request $r): Response
    {
        $r->session->data = [];
        $r->session->destroy = true;

        return $this->redirect('/admin/login');
    }

    /**
     * @param array{user: string, email: string} $values
     * @param list<string> $errors
     */
    public function startPage(Request $r, array $values = ['user' => '', 'email' => ''], array $errors = [], int $status = 200): Response
    {
        return $this->app->auth->isDefault()
            ? $this->render('start', $r, ['v' => $values, 'errors' => $errors, 'pageTitle' => 'Eigenen Login festlegen'], $status)
            : $this->redirect('/admin');
    }

    public function saveStart(Request $r): Response
    {
        if (!$this->app->auth->isDefault()) {
            return $this->redirect('/admin');
        }
        $values = ['user' => trim($r->post['user'] ?? ''), 'email' => trim($r->post['email'] ?? '')];
        $new = $r->post['new'] ?? '';
        if ($new !== ($r->post['confirm'] ?? '')) {
            return $this->startPage($r, $values, [self::MISMATCH], 422);
        }
        try {
            $this->app->auth->setup($values['user'], $values['email'], $new);
        } catch (\InvalidArgumentException $e) {
            return $this->startPage($r, $values, [$e->getMessage()], 422);
        }
        $this->renewSession($r);

        return $this->redirect('/admin');
    }

    public function requestReset(Request $r): Response
    {
        $code = $this->app->auth->requestReset($r->post['user'] ?? '', $this->counter($r), $r->now);
        if ($code !== null) {
            $text = "Hallo,\n\nmit diesem Code legst du ein neues Passwort fest:\n\n$code\n\nEr gilt 15 Minuten und nur einmal.\n\n"
                . 'Hast du das nicht angefordert? Dann ignoriere diese Mail, dein Passwort bleibt, wie es ist.';
            // Erst nach der Antwort, sonst verriete die Dauer, ob es den Namen gibt. Scheitert sie, steht der Grund im Log des Servers.
            $send = fn(): ?string => $this->sendMail('Neues Passwort: ' . $this->app->site['title'], $text);
            $this->app->later === null ? $send() : ($this->app->later)($send);
        }

        return $this->redirect('/admin/reset'); // immer gleich, sonst ließe sich der Benutzername erraten
    }

    /** @param list<string> $errors */
    public function resetPage(Request $r, array $errors = [], int $status = 200): Response
    {
        return $this->render('reset', $r, ['errors' => $errors, 'pageTitle' => 'Neues Passwort'], $status);
    }

    public function resetPassword(Request $r): Response
    {
        $new = $r->post['new'] ?? '';
        $errors = $new === ($r->post['confirm'] ?? '') ? $this->app->auth->resetPassword($r->post['code'] ?? '', $new, $this->counter($r), $r->now) : [self::MISMATCH];

        if ($errors !== []) {
            return $this->resetPage($r, $errors, 422);
        }
        $r->session->device = $this->app->auth->newDevice();
        $this->sendMail('Passwort geändert: ' . $this->app->site['title'], "Hallo,\n\nüber „Passwort vergessen“ wurde eben ein neues Passwort festgelegt.\n\n" . self::NOT_YOU);

        return $this->redirect('/admin/login?reset=1');
    }

    /** @param list<string> $errors */
    public function passwordPage(Request $r, array $errors = [], int $status = 200): Response
    {
        return $this->render('password', $r, ['email' => $this->app->auth->identity()['email'], 'errors' => $errors, 'pageTitle' => 'Passwort ändern'], $status);
    }

    public function changePassword(Request $r): Response
    {
        $new = $r->post['new'] ?? '';
        if ($new !== ($r->post['confirm'] ?? '')) {
            return $this->passwordPage($r, [self::MISMATCH], 422);
        }
        [$errors, $code] = $this->app->auth->requestPasswordChange($r->post['current'] ?? '', $new, $this->counter($r), $r->now);
        if ($errors !== []) {
            return $this->passwordPage($r, $errors, 422);
        }

        return $this->sendCode($code, 'das neue Passwort') ? $this->redirect('/admin/confirm') : $this->passwordPage($r, [self::MAIL_FAILED], 502);
    }

    /**
     * @param array{user: string, email: string}|null $values
     * @param list<string> $errors
     */
    public function identityPage(Request $r, ?array $values = null, array $errors = [], int $status = 200): Response
    {
        return $this->render('identity', $r, ['v' => $values ?? $this->app->auth->identity(), 'errors' => $errors, 'pageTitle' => 'Benutzername und E-Mail'], $status);
    }

    public function changeIdentity(Request $r): Response
    {
        $values = ['user' => trim($r->post['user'] ?? ''), 'email' => trim($r->post['email'] ?? '')];
        [$errors, $code] = $this->app->auth->requestIdentityChange($r->post['password'] ?? '', $values['user'], $values['email'], $this->counter($r), $r->now);
        if ($errors !== []) {
            return $this->identityPage($r, $values, $errors, 422);
        }

        return $this->sendCode($code, 'Benutzername und E-Mail') ? $this->redirect('/admin/confirm') : $this->identityPage($r, $values, [self::MAIL_FAILED], 502);
    }

    /** Schickt den Code an die hinterlegte (bei einer neuen E-Mail also die bisherige) Adresse. */
    private function sendCode(string $code, string $what): bool
    {
        $text = "Hallo,\n\nmit diesem Code bestätigst du im Dashboard $what:\n\n$code\n\nEr gilt 15 Minuten und nur einmal.\n\n"
            . "Warst du das nicht? Dann kennt jemand dein Passwort. Ohne den Code ändert sich nichts, aber ändere dein Passwort bald selbst.";
        $sent = $this->sendMail('Code zum Bestätigen: ' . $this->app->site['title'], $text) === null;
        if (!$sent) {
            $this->app->auth->cancelChange();
        }

        return $sent;
    }

    /** @param list<string> $errors */
    public function confirmPage(Request $r, array $errors = [], int $status = 200): Response
    {
        if ($errors === [] && $this->app->auth->pendingChange($r->now) === null) {
            return $this->redirect('/admin/setup');
        }

        return $this->render('confirm', $r, ['email' => $this->app->auth->identity()['email'], 'errors' => $errors, 'pageTitle' => 'Änderung bestätigen'], $status);
    }

    public function confirmChange(Request $r): Response
    {
        $kind = $this->app->auth->pendingChange($r->now);
        $errors = $this->app->auth->confirmChange($r->post['code'] ?? '', $this->counter($r), $r->now);
        if ($errors !== []) {
            return $this->confirmPage($r, $errors, 422);
        }
        $this->renewSession($r);

        return $this->redirect("/admin/$kind?saved=1");
    }

    /**
     * @param list<string> $errors
     * @param list<string> $codes frisch erzeugte Ersatzcodes; nur in der Antwort auf das Einschalten, nie gespeichert
     */
    public function totpPage(Request $r, array $errors = [], int $status = 200, array $codes = []): Response
    {
        $enabled = $this->app->auth->totpEnabled();
        // Der neue Schlüssel wartet in der Session, bis ein Code aus der App ihn bestätigt; Neuladen ändert ihn nicht.
        $secret = $enabled === false ? $r->session->data['totp_new'] ??= Totp::generateSecret() : '';
        $uri = $enabled === false ? Totp::uri($secret, $this->app->auth->identity()['user'], $this->app->site['title']) : '';

        return $this->render('totp', $r, [
            'enabled' => $enabled,
            'codes' => $codes,
            'left' => $this->app->auth->recoveryLeft(),
            'secret' => $secret,
            'uri' => $uri,
            'qr' => $uri === '' ? '' : Qr::svg($uri, 'QR-Code zum Einrichten der Authenticator-App'),
            'errors' => $errors,
            'pageTitle' => 'Zwei-Faktor-Authentifizierung',
        ], $status);
    }

    public function saveTotp(Request $r): Response
    {
        $password = $r->post['password'] ?? '';
        if ($this->app->auth->totpEnabled() !== false) {
            $errors = $this->app->auth->disableTotp($password, $this->secondFactor($r), $this->counter($r), $r->now);
            if ($errors !== []) {
                return $this->totpPage($r, $errors, 422);
            }
            $this->renewSession($r);
            $this->sendMail('Zwei-Faktor-Authentifizierung aus: ' . $this->app->site['title'], "Hallo,\n\ndie Zwei-Faktor-Authentifizierung wurde eben ausgeschaltet.\n\n" . self::NOT_YOU);

            return $this->redirect('/admin/totp?saved=1');
        }
        $secret = $r->session->data['totp_new'] ?? null;
        [$errors, $codes] = is_string($secret)
            ? $this->app->auth->enableTotp($password, $secret, $this->secondFactor($r), $this->counter($r), $r->now)
            : [['Die Sitzung ist abgelaufen. Bitte den neuen Code scannen.'], []];
        if ($errors !== []) {
            return $this->totpPage($r, $errors, 422);
        }
        unset($r->session->data['totp_new']);
        $this->renewSession($r);

        return $this->totpPage($r, codes: $codes);
    }

    /** Nach einer Änderung am Zugang: Diese Sitzung gilt weiter (mit neuer ID), alle anderen fliegen raus. */
    private function renewSession(Request $r): void
    {
        $r->session->data['stamp'] = $this->app->auth->stamp();
        $r->session->regenerate = true;
        $r->session->device = $this->app->auth->newDevice();
    }

    public function forgotPage(Request $r): Response
    {
        return $this->render('forgot', $r, ['pageTitle' => 'Passwort vergessen']);
    }
}
