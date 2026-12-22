<?php

declare(strict_types=1);

namespace Blocc\Models;

use Blocc\Core\AtomicFile;
use Blocc\Core\Contrast;

/**
 * Vom Betreiber im Admin änderbare Einstellungen, als eine JSON-Datei (content/settings.json).
 * Nur bekannte Felder; jeder gelesene Wert wird neu geprüft, ein kaputter Wert fällt auf seinen Standard zurück.
 */
final class Settings
{
    public const THEMES = ['system', 'light', 'dark'];
    /** Felder der Profilseite; sie gehören nicht zu den Einstellungen. */
    public const LINKS = ['website', 'github', 'linkedin', 'x', 'youtube', 'instagram', 'discord'];

    /** Profil-Links: Schlüssel => [Beschriftung, Icon im Sprite, Beispiel als Platzhalter]. */
    public const NETWORKS = [
        'website' => ['Website', 'globe', 'example.org'],
        'github' => ['GitHub', 'github', 'github.com/name'],
        'linkedin' => ['LinkedIn', 'linkedin', 'linkedin.com/in/name'],
        'x' => ['Twitter', 'twitter-x', 'x.com/name'],
        'youtube' => ['YouTube', 'youtube', 'youtube.com/@name'],
        'instagram' => ['Instagram', 'instagram', 'instagram.com/name'],
        'discord' => ['Discord', 'discord', 'discord.gg/einladung'],
    ];
    public const PROFILE = ['author', 'bio', 'avatar', ...self::LINKS];
    /** Kommen als Datei-Upload, nie als Text: Schlüssel => Beschriftung. */
    public const LOGOS = ['logo' => 'Logo', 'logo_dark' => 'Logo (Dark Mode)'];
    public const LIGHT_BACKGROUND = '#f6f2e8'; // Seitenfläche im Hellmodus (Papier, Gegenstück zum Cremetext des Dunkelmodus)
    public const DARK_BACKGROUND = '#232323';  // Seitenfläche im Dunkelmodus (night-900)

    /** @param array{title: string, tagline: string, per_page: int} $defaults */
    public function __construct(private readonly string $file, private readonly array $defaults) {}

    /** @return array{title: string, tagline: string, per_page: int, theme: string, accent: string, accent_dark: string, footer_text: string, contact_email: string, author: string, bio: string, avatar: string, logo: string, logo_dark: string, website: string, github: string, linkedin: string, x: string, youtube: string, instagram: string, discord: string, toc_min: int, related_count: int, reading_time: bool, sidebar: string, reading_width: int, font_size: int, body_font: string, show_search: bool} */
    public function all(): array
    {
        $stored = $this->read();
        $out = [];
        foreach ($this->base() as $key => $default) {
            $raw = $stored[$key] ?? null;
            [$value, $error] = is_scalar($raw) ? $this->check($key, (string) $raw) : [null, 'fehlt'];
            $out[$key] = $error === null ? $value : $default;
        }

        /** @var array{title: string, tagline: string, per_page: int, theme: string, accent: string, accent_dark: string, footer_text: string, contact_email: string, author: string, bio: string, avatar: string, logo: string, logo_dark: string, website: string, github: string, linkedin: string, x: string, youtube: string, instagram: string, discord: string, toc_min: int, related_count: int, reading_time: bool, sidebar: string, reading_width: int, font_size: int, body_font: string, show_search: bool} $out */
        return $out;
    }

    /**
     * Prüft alle Felder und speichert nur, wenn keines einen Fehler hat.
     *
     * @param array<string, mixed> $input
     * @param list<string>|null $only nur diese Felder kommen aus $input (fehlend = leer/abgehakt-aus), alle anderen bleiben, wie gespeichert
     * @return array<string, string> Fehlertext je Feld; leer = gespeichert
     */
    public function save(array $input, ?array $only = null): array
    {
        $stored = $this->all();
        $values = [];
        $errors = [];
        foreach (array_keys($this->base()) as $key) {
            $raw = $only === null || in_array($key, $only, true) ? ($input[$key] ?? '') : $stored[$key];
            if (is_bool($raw)) {
                $raw = $raw ? '1' : '';
            }
            [$value, $error] = $this->check($key, is_scalar($raw) ? (string) $raw : '');
            if ($error !== null) {
                $errors[$key] = $error;
            } else {
                $values[$key] = $value;
            }
        }
        if ($errors === []) {
            AtomicFile::write($this->file, json_encode($values, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        }

        return $errors;
    }

    /** @return array<string, string|int|bool> */
    private function base(): array
    {
        return [
            'title' => $this->defaults['title'],
            'tagline' => $this->defaults['tagline'],
            'per_page' => $this->defaults['per_page'],
            'theme' => 'system',
            'accent' => '#93501a',
            'accent_dark' => '#d4a278',
            'footer_text' => '',
            'contact_email' => '',
            'author' => '',
            'bio' => '',
            'avatar' => '',
            'logo' => '',
            'logo_dark' => '',
            'website' => '',
            'github' => '',
            'linkedin' => '',
            'x' => '',
            'youtube' => '',
            'instagram' => '',
            'discord' => '',
            'toc_min' => 3,
            'related_count' => 3,
            'reading_time' => true,
            'sidebar' => 'right',
            'reading_width' => 70,
            'font_size' => 18,
            'body_font' => 'serif',
            'show_search' => true,
        ];
    }

    /** @return array{0: string|int|bool|null, 1: string|null} [normalisierter Wert, Fehlertext] */
    private function check(string $key, string $raw): array
    {
        $raw = trim($raw);
        // Profil-Links ohne Schema („github.com/alex“) bekommen https:// vorangestellt; alles mit Doppelpunkt (javascript:, http:) bleibt unverändert und fällt durch die Prüfung.
        if (in_array($key, self::LINKS, true) && $raw !== '' && !str_contains($raw, ':')) {
            $raw = 'https://' . $raw;
        }

        return match ($key) {
            'title' => $raw === '' ? [null, 'Titel fehlt.'] : $this->text($raw, 120),
            'tagline' => $this->text($raw, 200),
            'footer_text' => $this->text($raw, 300),
            'per_page' => ctype_digit($raw) && (int) $raw >= 1 && (int) $raw <= 50 ? [(int) $raw, null] : [null, 'Zahl von 1 bis 50 eingeben.'],
            'theme' => in_array($raw, self::THEMES, true) ? [$raw, null] : [null, 'Ungültige Auswahl.'],
            'accent' => $this->accent($raw, self::LIGHT_BACKGROUND, 'dem hellen Hintergrund'),
            'accent_dark' => $this->accent($raw, self::DARK_BACKGROUND, 'dem dunklen Hintergrund'),
            'contact_email' => $raw === '' || (mb_strlen($raw) <= 254 && filter_var($raw, FILTER_VALIDATE_EMAIL) !== false) ? [$raw, null] : [null, 'Keine gültige E-Mail-Adresse.'],
            'toc_min' => $this->number($raw, 0, 10),
            'related_count' => $this->number($raw, 0, 6),
            'reading_width' => $this->choice((int) $raw, [60, 65, 70, 75]),
            'font_size' => $this->choice((int) $raw, [17, 18, 19, 20]),
            'sidebar' => $this->choice($raw, ['right', 'none']),
            'body_font' => $this->choice($raw, ['serif', 'sans']),
            'reading_time', 'show_search' => [$raw === '1', null],
            'author' => $this->text($raw, 80),
            'bio' => $this->text($raw, 400),
            'avatar', 'logo', 'logo_dark' => preg_match('/^[a-z0-9-]{0,100}$/', $raw) === 1 ? [$raw, null] : [null, 'Ungültiger Bildname.'],
            'website', 'github', 'linkedin', 'x', 'youtube', 'instagram', 'discord' => $raw === '' || (mb_strlen($raw) <= 200 && str_starts_with($raw, 'https://') && filter_var($raw, FILTER_VALIDATE_URL) !== false) ? [$raw, null] : [null, 'Bitte eine URL mit https:// angeben (höchstens 200 Zeichen).'],
            default => [null, 'Unbekanntes Feld.'],
        };
    }

    /** @return array{0: int|null, 1: string|null} */
    private function number(string $raw, int $min, int $max): array
    {
        return preg_match('/^\d{1,2}$/', $raw) === 1 && (int) $raw >= $min && (int) $raw <= $max ? [(int) $raw, null] : [null, "Zahl von $min bis $max eingeben."];
    }

    /**
     * @template T of string|int
     * @param T $value
     * @param list<T> $allowed
     * @return array{0: T|null, 1: string|null}
     */
    private function choice(string|int $value, array $allowed): array
    {
        return in_array($value, $allowed, true) ? [$value, null] : [null, 'Ungültige Auswahl.'];
    }

    /** @return array{0: string|null, 1: string|null} */
    private function text(string $raw, int $max): array
    {
        return mb_strlen($raw) <= $max ? [$raw, null] : [null, "Zu lang (höchstens $max Zeichen)."];
    }

    /** @return array{0: string|null, 1: string|null} */
    private function accent(string $raw, string $background, string $against): array
    {
        if (!Contrast::isHex($raw)) {
            return [null, 'Farbe als Hex-Wert angeben, z. B. #93501a.'];
        }
        $hex = strtolower($raw);
        if (strlen($hex) === 4) {
            $hex = '#' . $hex[1] . $hex[1] . $hex[2] . $hex[2] . $hex[3] . $hex[3];
        }
        if (!Contrast::passes($hex, $background)) {
            $ratio = number_format(Contrast::ratio($hex, $background), 1, ',', '');

            return [null, "Kontrast zu gering: auf $against sind mindestens 4,5:1 nötig, diese Farbe hat $ratio:1."];
        }

        return [$hex, null];
    }

    /** @return array<string, mixed> */
    private function read(): array
    {
        $json = is_file($this->file) ? file_get_contents($this->file) : false;
        $data = $json === false ? null : json_decode($json, true);

        return is_array($data) ? $data : [];
    }
}
