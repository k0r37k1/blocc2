<?php declare(strict_types=1);

namespace Blocc\Controllers\Admin;

use Blocc\Core\Contrast;
use Blocc\Core\Request;
use Blocc\Core\Response;
use Blocc\Models\Settings;

/** Wie das Blog aussieht: Einstellungen, Profil, Custom Code. */
final class SettingsController extends Controller
{
    /**
     * @param array<string, mixed>|null $values Standard: gespeicherte Einstellungen; bei Fehlern die abgeschickte Eingabe
     * @param array<string, string> $errors
     */
    public function settingsPage(Request $r, ?array $values = null, array $errors = [], int $status = 200): Response
    {
        $values ??= $this->app->settings->all();
        $ratio = static fn (mixed $hex, string $background): ?string => is_string($hex) && Contrast::isHex($hex)
            ? number_format(Contrast::ratio($hex, $background), 1, ',', '')
            : null;

        return $this->render('settings', $r, [
            's' => $values,
            'logos' => array_map(fn (string $key) => $this->app->media->info($this->app->settings->all()[$key]), array_combine(array_keys(Settings::LOGOS), array_keys(Settings::LOGOS))),
            'errors' => $errors,
            'saved' => $errors === [] && ($r->query['saved'] ?? '') === '1',
            'contrastLight' => $ratio($values['accent'] ?? null, Settings::LIGHT_BACKGROUND),
            'contrastDark' => $ratio($values['accent_dark'] ?? null, Settings::DARK_BACKGROUND),
            'pageTitle' => 'Einstellungen',
        ], $status);
    }

    public function saveSettings(Request $r): Response
    {
        [$images, $errors] = $this->imageFields($r, array_keys(Settings::LOGOS));
        $errors = $errors !== [] ? $errors : $this->app->settings->save($images + $r->post, only: array_values(array_diff(array_keys($this->app->settings->all()), Settings::PROFILE)));
        if ($errors !== []) {
            $keep = array_replace($this->app->settings->all(), $r->post);
            foreach (['reading_time', 'show_search'] as $box) {
                $keep[$box] = isset($r->post[$box]); // nicht gesendet heißt abgehakt: sonst käme der Standard zurück
            }

            return $this->settingsPage($r, $keep, $errors, 422);
        }
        $this->invalidateCache();

        return $this->redirect('/admin/settings?saved=1');
    }

    /**
     * Bilder in Einstellungen und Profil kommen nicht als Text, sondern als Datei ({Feld}_file):
     * ohne neue Datei bleibt das gespeicherte, mit {Feld}_remove fällt es weg.
     *
     * @param list<'avatar'|'logo'|'logo_dark'> $keys
     * @return array{0: array<string, string>, 1: array<string, string>} [Bildname je Feld, Fehlertext je Dateifeld]
     */
    private function imageFields(Request $r, array $keys): array
    {
        $values = [];
        $errors = [];
        foreach ($keys as $key) {
            $values[$key] = isset($r->post[$key . '_remove']) ? '' : $this->app->settings->all()[$key];
            $file = $r->files[$key . '_file'] ?? null;
            if ($file !== null) {
                try {
                    $values[$key] = $this->app->media->store($file['tmp_name'], $file['name']);
                } catch (\InvalidArgumentException $e) {
                    $errors[$key . '_file'] = $e->getMessage();
                }
            }
        }

        return [$values, $errors];
    }

    /**
     * @param array<string, mixed>|null $values
     * @param array<string, string> $errors
     */
    public function profilePage(Request $r, ?array $values = null, array $errors = [], int $status = 200): Response
    {
        return $this->render('profile', $r, [
            's' => $values ?? $this->app->settings->all(),
            'errors' => $errors,
            'saved' => $errors === [] && ($r->query['saved'] ?? '') === '1',
            'avatar' => $this->app->media->info(($values ?? $this->app->settings->all())['avatar']),
            'pageTitle' => 'Profil',
        ], $status);
    }

    public function saveProfile(Request $r): Response
    {
        [$images, $errors] = $this->imageFields($r, ['avatar']);
        $post = $images + $r->post;
        $errors += $this->app->settings->save($post, only: Settings::PROFILE);
        if ($errors !== []) {
            return $this->profilePage($r, array_replace($this->app->settings->all(), array_intersect_key($post, array_flip(Settings::PROFILE))), $errors, 422);
        }
        $this->invalidateCache();

        return $this->redirect('/admin/profile?saved=1');
    }

    /**
     * @param array{css: string, js: string}|null $values
     * @param list<string> $errors
     */
    public function codePage(Request $r, ?array $values = null, array $errors = [], int $status = 200): Response
    {
        return $this->render('code', $r, [
            'v' => $values ?? ['css' => $this->app->custom->get('css'), 'js' => $this->app->custom->get('js')],
            'errors' => $errors,
            'saved' => ($r->query['saved'] ?? '') === '1',
            'pageTitle' => 'Custom Code',
        ], $status);
    }

    public function saveCode(Request $r): Response
    {
        $values = ['css' => $r->post['css'] ?? '', 'js' => $r->post['js'] ?? ''];
        $errors = [...$this->app->custom->check('css', $values['css']), ...$this->app->custom->check('js', $values['js'])];
        if ($errors !== []) {
            return $this->codePage($r, $values, $errors, 422);
        }
        $this->app->custom->save('css', $values['css']);
        $this->app->custom->save('js', $values['js']);
        $this->invalidateCache();

        return $this->redirect('/admin/code?saved=1');
    }
}
