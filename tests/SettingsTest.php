<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Models\Settings;
use PHPUnit\Framework\TestCase;

final class SettingsTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/blocc2-settings-' . bin2hex(random_bytes(4)) . '/settings.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        @rmdir(dirname($this->file));
    }

    private function settings(): Settings
    {
        return new Settings($this->file, ['title' => 'Standardtitel', 'tagline' => 'Standardzeile', 'per_page' => 10]);
    }

    /** @return array<string, string> */
    private function valid(array $override = []): array
    {
        return $override + [
            'title' => 'Mein Blog', 'tagline' => 'Notizen', 'per_page' => '12', 'theme' => 'light',
            'accent' => '#075985', 'accent_dark' => '#7dd3fc', 'footer_text' => 'Danke fürs Lesen.', 'contact_email' => 'hallo@example.org',
            'author' => '', 'bio' => '', 'avatar' => '', 'logo' => '', 'logo_dark' => '', 'website' => '', 'github' => '', 'linkedin' => '', 'x' => '', 'youtube' => '', 'instagram' => '', 'discord' => '',
            'toc_min' => '3', 'related_count' => '3', 'reading_time' => '1', 'sidebar' => 'right', 'reading_width' => '70', 'font_size' => '18', 'body_font' => 'serif', 'show_search' => '1',
        ];
    }

    public function testWithoutFileTheDefaultsApply(): void
    {
        $all = $this->settings()->all();

        self::assertSame('Standardtitel', $all['title']);
        self::assertSame(10, $all['per_page']);
        self::assertSame('system', $all['theme']);
        self::assertSame('#93501a', $all['accent']);
        self::assertSame('#d4a278', $all['accent_dark']);
        self::assertSame('', $all['footer_text']);
        self::assertSame('', $all['contact_email']);
    }

    public function testSavedValuesOverrideDefaults(): void
    {
        self::assertSame([], $this->settings()->save($this->valid()));

        $all = $this->settings()->all();
        self::assertSame('Mein Blog', $all['title']);
        self::assertSame(12, $all['per_page']);
        self::assertSame('light', $all['theme']);
        self::assertSame('hallo@example.org', $all['contact_email']);
    }

    public function testUnknownKeysInTheFileAreIgnored(): void
    {
        mkdir(dirname($this->file));
        file_put_contents($this->file, json_encode(['title' => 'Aus Datei', 'evil' => '<script>', 'url' => 'https://evil.example']));

        $all = $this->settings()->all();

        self::assertSame('Aus Datei', $all['title']);
        self::assertArrayNotHasKey('evil', $all);
        self::assertArrayNotHasKey('url', $all);
    }

    public function testCorruptFileFallsBackToDefaults(): void
    {
        mkdir(dirname($this->file));
        file_put_contents($this->file, '{kaputt');

        self::assertSame('Standardtitel', $this->settings()->all()['title']);
    }

    public function testInvalidStoredValueFallsBackPerField(): void
    {
        mkdir(dirname($this->file));
        file_put_contents($this->file, json_encode(['title' => 'Gut', 'per_page' => 9999, 'theme' => 'neon', 'accent' => 'rot']));

        $all = $this->settings()->all();

        self::assertSame('Gut', $all['title']);
        self::assertSame(10, $all['per_page']);
        self::assertSame('system', $all['theme']);
        self::assertSame('#93501a', $all['accent']);
    }

    public function testErrorsAreReportedPerFieldAndNothingIsWritten(): void
    {
        $errors = $this->settings()->save($this->valid([
            'title' => '   ', 'per_page' => '0', 'theme' => 'neon', 'accent' => '#ffee00', 'accent_dark' => '#202020', 'contact_email' => 'kein-mail',
        ]));

        self::assertSame(['title', 'per_page', 'theme', 'accent', 'accent_dark', 'contact_email'], array_keys($errors));
        self::assertFileDoesNotExist($this->file);
    }

    public function testAccentMustReachMinimumContrast(): void
    {
        $errors = $this->settings()->save($this->valid(['accent' => '#777777']));

        self::assertArrayHasKey('accent', $errors);
        self::assertStringContainsString('4,5', $errors['accent']);
    }

    public function testDarkAccentIsCheckedAgainstTheDarkBackground(): void
    {
        self::assertArrayHasKey('accent_dark', $this->settings()->save($this->valid(['accent_dark' => '#075985'])));
    }

    public function testHexIsNormalizedToSixDigitLowercase(): void
    {
        $this->settings()->save($this->valid(['accent' => '#038', 'accent_dark' => '#7DD3FC']));

        $all = $this->settings()->all();
        self::assertSame('#003388', $all['accent']);
        self::assertSame('#7dd3fc', $all['accent_dark']);
    }

    public function testTooLongTextsAreRejected(): void
    {
        $errors = $this->settings()->save($this->valid(['title' => str_repeat('a', 121), 'tagline' => str_repeat('a', 201), 'footer_text' => str_repeat('a', 301)]));

        self::assertSame(['title', 'tagline', 'footer_text'], array_keys($errors));
    }

    public function testEmptyOptionalFieldsAreAllowed(): void
    {
        self::assertSame([], $this->settings()->save($this->valid(['tagline' => '', 'footer_text' => '', 'contact_email' => ''])));
    }


    public function testProfileFieldsDefaultToEmptyAndAreSaved(): void
    {
        foreach (['author', 'bio', ...Settings::LINKS] as $key) {
            self::assertSame('', $this->settings()->all()[$key], $key);
        }
        $profile = ['author' => 'Alex', 'bio' => 'Schreibt über Dinge.', 'website' => 'https://example.org', 'github' => 'https://github.com/alex'];

        self::assertSame([], $this->settings()->save($this->valid($profile)));
        self::assertSame($profile, array_intersect_key($this->settings()->all(), $profile));
    }

    public function testLinkWithoutSchemeGetsHttpsAndStillHasToBeValid(): void
    {
        self::assertSame([], $this->settings()->save($this->valid(['website' => ' example.org/blog ', 'github' => 'github.com/alex'])));
        $all = $this->settings()->all();
        self::assertSame('https://example.org/blog', $all['website']);
        self::assertSame('https://github.com/alex', $all['github']);
        self::assertArrayHasKey('website', $this->settings()->save($this->valid(['website' => 'kein link mit leerzeichen'])));
    }

    /** @return iterable<string, array{string, string}> */
    public static function badProfileValues(): iterable
    {
        yield 'http statt https' => ['website', 'http://example.org'];
        yield 'javascript' => ['github', 'javascript:alert(1)'];
        yield 'zu lang' => ['github', 'https://example.org/' . str_repeat('a', 200)];
        yield 'Name zu lang' => ['author', str_repeat('a', 81)];
        yield 'Bio zu lang' => ['bio', str_repeat('a', 401)];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badProfileValues')]
    public function testInvalidProfileValuesAreRejectedPerField(string $field, string $value): void
    {
        $errors = $this->settings()->save($this->valid([$field => $value]));

        self::assertArrayHasKey($field, $errors);
        self::assertFileDoesNotExist($this->file);
    }


    public function testReadingAndLayoutDefaultsFollowTheResearch(): void
    {
        $all = $this->settings()->all();

        self::assertSame(3, $all['toc_min']);
        self::assertSame(3, $all['related_count']);
        self::assertTrue($all['reading_time']);
        self::assertSame('right', $all['sidebar']);
        self::assertSame(70, $all['reading_width']);
        self::assertSame(18, $all['font_size']);
        self::assertSame('serif', $all['body_font']);
        self::assertTrue($all['show_search']);
    }

    public function testReadingAndLayoutValuesAreStoredWithTheirTypes(): void
    {
        $input = $this->valid(['toc_min' => '0', 'related_count' => '6', 'sidebar' => 'none', 'reading_width' => '60', 'font_size' => '20', 'body_font' => 'sans']);
        unset($input['reading_time'], $input['show_search']);

        self::assertSame([], $this->settings()->save($input));

        $all = $this->settings()->all();
        self::assertSame(0, $all['toc_min']);
        self::assertSame(6, $all['related_count']);
        self::assertSame('none', $all['sidebar']);
        self::assertSame(60, $all['reading_width']);
        self::assertSame(20, $all['font_size']);
        self::assertSame('sans', $all['body_font']);
        self::assertFalse($all['reading_time'], 'abgehaktes Kästchen fehlt im Formular und heißt aus');
        self::assertFalse($all['show_search']);
    }

    public function testSettingsFileWithoutTheNewKeysKeepsTheirDefaults(): void
    {
        is_dir(dirname($this->file)) || mkdir(dirname($this->file), 0o777, true);
        file_put_contents($this->file, json_encode(['title' => 'Alt', 'per_page' => 5]));

        $all = $this->settings()->all();

        self::assertSame('Alt', $all['title']);
        self::assertSame(3, $all['toc_min']);
        self::assertTrue($all['reading_time']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function badReadingValues(): iterable
    {
        yield 'Verzeichnis zu groß' => ['toc_min', '11'];
        yield 'Verzeichnis negativ' => ['toc_min', '-1'];
        yield 'Verwandte zu viele' => ['related_count', '7'];
        yield 'Seitenleiste unbekannt' => ['sidebar', 'links'];
        yield 'Zeilenbreite unüblich' => ['reading_width', '120'];
        yield 'Schriftgröße zu klein' => ['font_size', '12'];
        yield 'Schriftart unbekannt' => ['body_font', 'comic'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badReadingValues')]
    public function testInvalidReadingValuesAreRejected(string $field, string $value): void
    {
        self::assertArrayHasKey($field, $this->settings()->save($this->valid([$field => $value])));
        self::assertFileDoesNotExist($this->file);
    }

    public function testSaveWithOnlyKeepsEveryOtherStoredValue(): void
    {
        $this->settings()->save($this->valid(['author' => 'Alex', 'title' => 'Alt', 'reading_time' => '1']));

        $errors = $this->settings()->save(['author' => 'Sam', 'title' => 'ignoriert'], only: ['author']);

        self::assertSame([], $errors);
        $all = $this->settings()->all();
        self::assertSame('Sam', $all['author']);
        self::assertSame('Alt', $all['title']);
        self::assertTrue($all['reading_time'], 'Häkchen bleiben erhalten');
        self::assertSame(12, $all['per_page']);
    }

    public function testSaveWithOnlyStillValidatesTheChosenFields(): void
    {
        $this->settings()->save($this->valid(['author' => 'Alex']));

        $errors = $this->settings()->save(['github' => 'http://unsicher.example'], only: ['github']);

        self::assertArrayHasKey('github', $errors);
        self::assertSame('', $this->settings()->all()['github']);
    }

    public function testAvatarIsAMediaNameOnly(): void
    {
        self::assertSame('', $this->settings()->all()['avatar']);
        self::assertSame([], $this->settings()->save($this->valid(['avatar' => 'ich-1a2b3c4d'])));
        self::assertSame('ich-1a2b3c4d', $this->settings()->all()['avatar']);
        self::assertArrayHasKey('avatar', $this->settings()->save($this->valid(['avatar' => '../geheim'])));
    }

    public function testDiscordInviteLinksAreAcceptedWithoutSchemeAndPlainHttpIsRejected(): void
    {
        $settings = $this->settings();

        $this->assertSame([], $settings->save($this->valid(['discord' => 'discord.gg/abc123'])));
        $this->assertSame('https://discord.gg/abc123', $settings->all()['discord']);
        $this->assertNotSame([], $settings->save($this->valid(['discord' => 'http://discord.gg/abc'])));
    }
}
