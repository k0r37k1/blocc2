<?php

declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Core\Totp;
use Blocc\Models\Auth;
use Blocc\Models\Login;
use Blocc\Models\LoginThrottle;
use PHPUnit\Framework\TestCase;

final class AuthTest extends TestCase
{
    private const PASSWORD = 'ein-langes-passwort-123';
    private const USER = 'alex';
    private const MAIL = 'alex@example.org';
    private const NOW = 1_800_000_000;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/blocc2-auth-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            is_file($f) && unlink($f);
        }
        is_dir($this->dir) && rmdir($this->dir);
    }

    private function auth(): Auth
    {
        // billige Hash-Parameter, damit die Tests schnell bleiben
        $options = defined('PASSWORD_ARGON2ID')
            ? ['memory_cost' => 1024, 'time_cost' => 1, 'threads' => 1]
            : ['cost' => 4];

        return new Auth($this->dir . '/admin.json', new LoginThrottle($this->dir . '/throttle.json', maxAttempts: 3, windowSeconds: 600), $options);
    }

    private function setupWithSecret(): string
    {
        $this->auth()->setup(self::USER, self::MAIL, self::PASSWORD);
        $secret = Totp::generateSecret();
        [$errors] = $this->auth()->enableTotp(self::PASSWORD, $secret, Totp::code($secret, self::NOW - 300), '1.1.1.1', self::NOW - 300);
        $this->assertSame([], $errors);

        return $secret;
    }

    /** @return list<string> */
    private function changePassword(string $current, string $new, string $ip, int $now): array
    {
        [$errors, $code] = $this->auth()->requestPasswordChange($current, $new, $ip, $now);

        return $errors !== [] ? $errors : $this->auth()->confirmChange($code, $ip, $now);
    }

    /** @return list<string> */
    private function changeIdentity(string $password, string $user, string $email, string $ip, int $now): array
    {
        [$errors, $code] = $this->auth()->requestIdentityChange($password, $user, $email, $ip, $now);

        return $errors !== [] ? $errors : $this->auth()->confirmChange($code, $ip, $now);
    }

    public function testSetupWritesAPrivateFileWithAHashNotThePassword(): void
    {
        $this->setupWithSecret();

        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->dir . '/admin.json')), -4));
        $raw = (string) file_get_contents($this->dir . '/admin.json');
        $this->assertStringNotContainsString(self::PASSWORD, $raw);
    }

    public function testSetupRejectsShortPasswords(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->auth()->setup(self::USER, self::MAIL, 'kurz');
    }

    public function testLoginWithPasswordAndCurrentCodeSucceeds(): void
    {
        $secret = $this->setupWithSecret();

        $this->assertSame(Login::Ok, $this->auth()->attempt(self::USER, self::PASSWORD, Totp::code($secret, self::NOW), '1.1.1.1', self::NOW));
    }

    public function testWrongPasswordOrWrongCodeFailsTheSameWay(): void
    {
        $secret = $this->setupWithSecret();

        $this->assertSame(Login::Failed, $this->auth()->attempt(self::USER, 'falsch-falsch-falsch', Totp::code($secret, self::NOW), '1.1.1.1', self::NOW));
        $this->assertSame(Login::Failed, $this->auth()->attempt(self::USER, self::PASSWORD, '000000', '1.1.1.1', self::NOW));
    }

    public function testACodeCannotBeUsedTwice(): void
    {
        $secret = $this->setupWithSecret();
        $code = Totp::code($secret, self::NOW);

        $this->assertSame(Login::Ok, $this->auth()->attempt(self::USER, self::PASSWORD, $code, '1.1.1.1', self::NOW));
        $this->assertSame(Login::Failed, $this->auth()->attempt(self::USER, self::PASSWORD, $code, '1.1.1.1', self::NOW + 5), 'Replay');
        $this->assertSame(Login::Ok, $this->auth()->attempt(self::USER, self::PASSWORD, Totp::code($secret, self::NOW + 30), '1.1.1.1', self::NOW + 30));
    }

    public function testBlockedAfterTooManyFailuresEvenWithCorrectCredentials(): void
    {
        $secret = $this->setupWithSecret();
        for ($i = 0; $i < 3; $i++) {
            $this->auth()->attempt(self::USER, 'falsch-falsch-falsch', '000000', '9.9.9.9', self::NOW + $i);
        }

        $this->assertSame(Login::Blocked, $this->auth()->attempt(self::USER, self::PASSWORD, Totp::code($secret, self::NOW), '9.9.9.9', self::NOW + 3));
        $this->assertSame(Login::Ok, $this->auth()->attempt(self::USER, self::PASSWORD, Totp::code($secret, self::NOW), '8.8.8.8', self::NOW + 3), 'andere IP bleibt frei');
    }

    public function testSuccessResetsTheFailureCounter(): void
    {
        $secret = $this->setupWithSecret();
        $this->auth()->attempt(self::USER, 'falsch-falsch-falsch', '000000', '1.1.1.1', self::NOW);
        $this->auth()->attempt(self::USER, 'falsch-falsch-falsch', '000000', '1.1.1.1', self::NOW + 1);
        $this->assertSame(Login::Ok, $this->auth()->attempt(self::USER, self::PASSWORD, Totp::code($secret, self::NOW + 2), '1.1.1.1', self::NOW + 2));

        for ($i = 0; $i < 2; $i++) {
            $this->auth()->attempt(self::USER, 'falsch-falsch-falsch', '000000', '1.1.1.1', self::NOW + 3 + $i);
        }
        $this->assertSame(Login::Ok, $this->auth()->attempt(self::USER, self::PASSWORD, Totp::code($secret, self::NOW + 60), '1.1.1.1', self::NOW + 60));
    }

    public function testWithoutSetupNobodyGetsIn(): void
    {
        $this->assertSame(Login::Failed, $this->auth()->attempt(self::USER, self::PASSWORD, '123456', '1.1.1.1', self::NOW));
    }

    public function testOldHashIsUpgradedOnSuccessfulLogin(): void
    {
        $secret = $this->setupWithSecret();
        $file = $this->dir . '/admin.json';
        $data = json_decode((string) file_get_contents($file), true);
        $data['hash'] = password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]);
        file_put_contents($file, json_encode($data));

        $this->assertSame(Login::Ok, $this->auth()->attempt(self::USER, self::PASSWORD, Totp::code($secret, self::NOW), '1.1.1.1', self::NOW));
        $after = json_decode((string) file_get_contents($file), true)['hash'];
        $this->assertNotSame($data['hash'], $after);
        $this->assertTrue(password_verify(self::PASSWORD, $after));
    }


    public function testChangePasswordNeedsTheCurrentOneAndKeepsTheTotpSecret(): void
    {
        $secret = $this->setupWithSecret();
        $auth = $this->auth();

        $this->assertSame(['Das aktuelle Passwort stimmt nicht.'], $this->changePassword('falsch-falsch-123', 'ein-neues-passwort-456', '1.1.1.1', self::NOW));
        $this->assertSame(['Das neue Passwort braucht mindestens 12 Zeichen.'], $this->changePassword(self::PASSWORD, 'kurz', '1.1.1.1', self::NOW));
        $this->assertSame([], $this->changePassword(self::PASSWORD, 'ein-neues-passwort-456', '1.1.1.1', self::NOW));

        $code = Totp::code($secret, self::NOW);
        $this->assertSame(Login::Failed, $this->auth()->attempt(self::USER, self::PASSWORD, $code, '2.2.2.2', self::NOW), 'altes Passwort gilt nicht mehr');
        $this->assertSame(Login::Ok, $this->auth()->attempt(self::USER, 'ein-neues-passwort-456', $code, '2.2.2.2', self::NOW), 'derselbe TOTP-Schlüssel gilt weiter');
    }

    public function testChangePasswordIsThrottledLikeLogin(): void
    {
        $this->setupWithSecret();
        $auth = $this->auth();
        for ($i = 0; $i < 3; $i++) {
            $this->changePassword('falsch-falsch-123', 'ein-neues-passwort-456', '9.9.9.9', self::NOW);
        }

        $this->assertSame(['Zu viele Versuche. Bitte später erneut versuchen.'], $this->changePassword(self::PASSWORD, 'ein-neues-passwort-456', '9.9.9.9', self::NOW));
    }

    public function testChangePasswordWithoutAnAccountSaysSo(): void
    {
        $this->assertSame(['Es ist noch kein eigener Login festgelegt.'], $this->changePassword('a', 'ein-neues-passwort-456', '1.1.1.1', self::NOW));
    }

    public function testTurningTotpOffNeedsPasswordAndCode(): void
    {
        $secret = $this->setupWithSecret();
        $auth = $this->auth();
        $code = Totp::code($secret, self::NOW);

        $this->assertSame(['Passwort oder Code stimmt nicht.'], $auth->disableTotp('falsch-falsch-123', $code, '1.1.1.1', self::NOW));
        $this->assertSame(['Passwort oder Code stimmt nicht.'], $auth->disableTotp(self::PASSWORD, '000000', '1.1.1.1', self::NOW));
        $this->assertTrue($auth->totpEnabled());
        $this->assertSame([], $auth->disableTotp(self::PASSWORD, $code, '1.1.1.1', self::NOW));

        $this->assertFalse($this->auth()->totpEnabled());
        $this->assertStringNotContainsString($secret, (string) file_get_contents($this->dir . '/admin.json'));
        $this->assertSame(Login::Failed, $this->auth()->attempt(self::USER, 'falsch-falsch-123', '', '2.2.2.2', self::NOW));
        $this->assertSame(Login::Ok, $this->auth()->attempt(self::USER, self::PASSWORD, '', '2.2.2.2', self::NOW));
    }

    public function testTotpIsOnlyTurnedOnWithAValidCodeForTheNewSecret(): void
    {
        $this->auth()->setup(self::USER, self::MAIL, self::PASSWORD);
        $auth = $this->auth();
        $this->assertFalse($auth->totpEnabled());
        $secret = Totp::generateSecret();
        $code = Totp::code($secret, self::NOW);

        $this->assertSame([['Das Passwort stimmt nicht.'], []], $auth->enableTotp('falsch-falsch-123', $secret, $code, '1.1.1.1', self::NOW));
        $this->assertSame([['Der Code passt nicht. Bitte den aktuellen Code aus der App eingeben.'], []], $auth->enableTotp(self::PASSWORD, $secret, '000000', '1.1.1.1', self::NOW));
        $this->assertFalse($auth->totpEnabled(), 'ein falscher Code sperrt niemanden aus');
        $this->assertSame([], $auth->enableTotp(self::PASSWORD, $secret, $code, '1.1.1.1', self::NOW)[0]);

        $this->assertTrue($auth->totpEnabled());
        $this->assertSame(Login::Failed, $auth->attempt(self::USER, self::PASSWORD, '', '2.2.2.2', self::NOW));
        $this->assertSame(Login::Failed, $auth->attempt(self::USER, self::PASSWORD, $code, '2.2.2.2', self::NOW), 'der Einrichtungs-Code ist verbraucht');
        $this->assertSame(Login::Ok, $auth->attempt(self::USER, self::PASSWORD, Totp::code($secret, self::NOW + 30), '2.2.2.2', self::NOW + 30));
    }

    public function testEachRecoveryCodeWorksOnceAndIsStoredHashed(): void
    {
        $this->auth()->setup(self::USER, self::MAIL, self::PASSWORD);
        $secret = Totp::generateSecret();
        [, $codes] = $this->auth()->enableTotp(self::PASSWORD, $secret, Totp::code($secret, self::NOW), '1.1.1.1', self::NOW);

        $this->assertCount(10, array_unique($codes));
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{4}-[A-Z2-7]{4}-[A-Z2-7]{4}$/', $codes[0]);
        $this->assertStringNotContainsString(str_replace('-', '', $codes[0]), str_replace('-', '', (string) file_get_contents($this->dir . '/admin.json')));
        $this->assertSame(10, $this->auth()->recoveryLeft());

        $this->assertSame(Login::Failed, $this->auth()->attempt(self::USER, 'falsch-falsch-123', $codes[0], '1.1.1.1', self::NOW), 'ein Ersatzcode ersetzt nicht das Passwort');
        $this->assertSame(10, $this->auth()->recoveryLeft(), 'ein falsches Passwort verbraucht keinen Ersatzcode');
        $this->assertSame(Login::Ok, $this->auth()->attempt(self::USER, self::PASSWORD, ' ' . strtolower(str_replace('-', ' ', $codes[0])), '1.1.1.1', self::NOW), 'Schreibweise egal');
        $this->assertSame(Login::Failed, $this->auth()->attempt(self::USER, self::PASSWORD, $codes[0], '1.1.1.1', self::NOW), 'nur einmal');
        $this->assertSame(9, $this->auth()->recoveryLeft());
        $this->assertSame([], $this->auth()->disableTotp(self::PASSWORD, $codes[1], '1.1.1.1', self::NOW), 'Handy weg: Ausschalten geht mit Ersatzcode');
        $this->assertSame(0, $this->auth()->recoveryLeft());
    }

    public function testTurningTotpOffIsThrottledLikeLogin(): void
    {
        $secret = $this->setupWithSecret();
        for ($i = 0; $i < 3; $i++) {
            $this->auth()->disableTotp(self::PASSWORD, '000000', '9.9.9.9', self::NOW);
        }

        $this->assertSame(['Zu viele Versuche. Bitte später erneut versuchen.'], $this->auth()->disableTotp(self::PASSWORD, Totp::code($secret, self::NOW), '9.9.9.9', self::NOW));
        $this->assertTrue($this->auth()->totpEnabled());
    }

    public function testTheStampChangesWithTheCredentialsButNotWithALogin(): void
    {
        $this->assertSame('', $this->auth()->stamp());
        $secret = $this->setupWithSecret();
        $before = $this->auth()->stamp();
        $this->auth()->attempt(self::USER, self::PASSWORD, Totp::code($secret, self::NOW), '1.1.1.1', self::NOW);
        $this->assertSame($before, $this->auth()->stamp());

        $this->changePassword(self::PASSWORD, 'ein-neues-passwort-456', '1.1.1.1', self::NOW);
        $afterPassword = $this->auth()->stamp();
        $this->assertNotSame($before, $afterPassword);
        $this->auth()->disableTotp('ein-neues-passwort-456', Totp::code($secret, self::NOW + 30), '1.1.1.1', self::NOW + 30);
        $this->assertNotSame($afterPassword, $this->auth()->stamp());
    }

    public function testAccessFilesFromBeforeRecoveryCodesStillWork(): void
    {
        $secret = $this->setupWithSecret();
        $file = $this->dir . '/admin.json';
        $data = json_decode((string) file_get_contents($file), true);
        unset($data['recovery']);
        file_put_contents($file, json_encode($data));

        $this->assertSame(Login::Ok, $this->auth()->attempt(self::USER, self::PASSWORD, Totp::code($secret, self::NOW), '1.1.1.1', self::NOW));
    }

    public function testWithoutAnAccountTotpHasNoState(): void
    {
        $this->assertNull($this->auth()->totpEnabled());
        $this->assertSame(['Es ist noch kein eigener Login festgelegt.'], $this->auth()->disableTotp('a', '', '1.1.1.1', self::NOW));
    }

    // ---------- Benutzername und E-Mail ----------

    public function testLoginNeedsTheRightUserNameOrEmailBesidesThePassword(): void
    {
        $this->auth()->setup(self::USER, self::MAIL, self::PASSWORD);
        $login = fn(string $name): Login => $this->auth()->attempt($name, self::PASSWORD, '', '1.1.1.1', self::NOW);

        $this->assertSame(Login::Ok, $login('alex'));
        $this->assertSame(Login::Ok, $login(' ALEX@example.org '), 'Groß-/Kleinschreibung und Leerzeichen egal');
        $this->assertSame(Login::Failed, $login('sam'));
        $this->assertSame(Login::Failed, $login(''), 'Passwort allein reicht nicht');
    }

    public function testSetupNeedsAnEmailBecauseConfirmationCodesGoThere(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->auth()->setup(self::USER, '', self::PASSWORD);
    }

    public function testWrongUserNamesCountAsFailedAttempts(): void
    {
        $this->auth()->setup(self::USER, self::MAIL, self::PASSWORD);
        for ($i = 0; $i < 5; $i++) {
            $this->auth()->attempt('sam', self::PASSWORD, '', '9.9.9.9', self::NOW);
        }

        $this->assertSame(Login::Blocked, $this->auth()->attempt('alex', self::PASSWORD, '', '9.9.9.9', self::NOW));
    }

    public function testChangingTheIdentityNeedsThePasswordAndEndsOtherSessions(): void
    {
        $this->auth()->setup(self::USER, self::MAIL, self::PASSWORD);
        $stamp = $this->auth()->stamp();

        $this->assertNotSame([], $this->changeIdentity('falsch-falsch-123', 'sam', 'sam@example.org', '1.1.1.1', self::NOW));
        $this->assertNotSame([], $this->changeIdentity(self::PASSWORD, 'a b', self::MAIL, '1.1.1.1', self::NOW), 'Name ungültig');
        $this->assertNotSame([], $this->changeIdentity(self::PASSWORD, 'sam', 'keine-mail', '1.1.1.1', self::NOW));
        $this->assertSame(['user' => 'alex', 'email' => self::MAIL], $this->auth()->identity());

        $this->assertSame([], $this->changeIdentity(self::PASSWORD, 'sam', 'sam@example.org', '1.1.1.1', self::NOW));
        $this->assertSame(['user' => 'sam', 'email' => 'sam@example.org'], $this->auth()->identity());
        $this->assertNotSame($stamp, $this->auth()->stamp());
        $this->assertSame(Login::Failed, $this->auth()->attempt('alex', self::PASSWORD, '', '1.1.1.1', self::NOW));
    }

    public function testIdentitySurvivesPasswordAndTwoFactorChanges(): void
    {
        $this->auth()->setup(self::USER, self::MAIL, self::PASSWORD);
        $secret = Totp::generateSecret();
        $this->auth()->enableTotp(self::PASSWORD, $secret, Totp::code($secret, self::NOW), '1.1.1.1', self::NOW);
        $this->changePassword(self::PASSWORD, 'ein-neues-passwort-456', '1.1.1.1', self::NOW);
        $this->auth()->disableTotp('ein-neues-passwort-456', Totp::code($secret, self::NOW + 30), '1.1.1.1', self::NOW + 30);

        $this->assertFalse($this->auth()->totpEnabled());
        $this->assertSame(['user' => 'alex', 'email' => self::MAIL], $this->auth()->identity());
    }

    // ---------- Bestätigung per Mail-Code ----------

    public function testANewPasswordOnlyCountsAfterTheCodeIsConfirmed(): void
    {
        $this->auth()->setup(self::USER, self::MAIL, self::PASSWORD);
        [$errors, $code] = $this->auth()->requestPasswordChange(self::PASSWORD, 'ein-neues-passwort-456', '1.1.1.1', self::NOW);

        $this->assertSame([], $errors);
        $this->assertSame('password', $this->auth()->pendingChange(self::NOW));
        $this->assertSame(Login::Failed, $this->auth()->attempt(self::USER, 'ein-neues-passwort-456', '', '2.2.2.2', self::NOW));
        $this->assertSame(Login::Ok, $this->auth()->attempt(self::USER, self::PASSWORD, '', '2.2.2.2', self::NOW));
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            $this->assertStringNotContainsString($code, (string) file_get_contents($file), 'Code steht nirgends im Klartext');
            $this->assertStringNotContainsString('ein-neues-passwort-456', (string) file_get_contents($file));
        }

        $this->assertNotSame([], $this->auth()->confirmChange('AAAA-AAAA-AAAA', '1.1.1.1', self::NOW));
        $this->assertSame([], $this->auth()->confirmChange(' ' . strtolower($code), '1.1.1.1', self::NOW + 60));
        $this->assertNull($this->auth()->pendingChange(self::NOW + 60));
        $this->assertSame(Login::Ok, $this->auth()->attempt(self::USER, 'ein-neues-passwort-456', '', '2.2.2.2', self::NOW + 60));
        $this->assertNotSame([], $this->auth()->confirmChange($code, '1.1.1.1', self::NOW + 61), 'gilt nur einmal');
    }

    public function testTheCodeExpiresAndANewRequestReplacesTheOldOne(): void
    {
        $this->auth()->setup(self::USER, self::MAIL, self::PASSWORD);
        [, $old] = $this->auth()->requestPasswordChange(self::PASSWORD, 'ein-neues-passwort-456', '1.1.1.1', self::NOW);
        [, $new] = $this->auth()->requestPasswordChange(self::PASSWORD, 'ein-neues-passwort-456', '1.1.1.1', self::NOW);

        $this->assertNotSame([], $this->auth()->confirmChange($old, '1.1.1.1', self::NOW));
        $this->assertNotSame([], $this->auth()->confirmChange($new, '1.1.1.1', self::NOW + 901));
        $this->assertNull($this->auth()->pendingChange(self::NOW + 901));
    }

    public function testACodeDiesWhenTheCredentialsChangeMeanwhile(): void
    {
        $this->auth()->setup(self::USER, self::MAIL, self::PASSWORD);
        [, $code] = $this->auth()->requestPasswordChange(self::PASSWORD, 'ein-neues-passwort-456', '1.1.1.1', self::NOW);
        $this->auth()->setup(self::USER, self::MAIL, 'per-terminal-gesetzt-789');

        $this->assertNotSame([], $this->auth()->confirmChange($code, '1.1.1.1', self::NOW));
        $this->assertSame(Login::Ok, $this->auth()->attempt(self::USER, 'per-terminal-gesetzt-789', '', '2.2.2.2', self::NOW));
    }

    public function testGuessingCodesIsThrottledAndAChangeCanBeCancelled(): void
    {
        $this->auth()->setup(self::USER, self::MAIL, self::PASSWORD);
        [, $code] = $this->auth()->requestPasswordChange(self::PASSWORD, 'ein-neues-passwort-456', '1.1.1.1', self::NOW);
        for ($i = 0; $i < 3; $i++) {
            $this->auth()->confirmChange('AAAA-AAAA-AAAA', '9.9.9.9', self::NOW);
        }
        $this->assertNotSame([], $this->auth()->confirmChange($code, '9.9.9.9', self::NOW), 'gesperrt trotz richtigem Code');

        $this->auth()->cancelChange();
        $this->assertNull($this->auth()->pendingChange(self::NOW));
        $this->assertNotSame([], $this->auth()->confirmChange($code, '1.1.1.1', self::NOW));
    }

    // ---------- Auslieferungs-Login ----------

    public function testAFreshCopyOpensOnlyWithThePasswordFromTheServer(): void
    {
        $this->assertTrue($this->auth()->isDefault());
        $this->assertSame(Login::Failed, $this->auth()->attempt('admin', '', '', '1.1.1.1', self::NOW), 'ohne Datei gibt es kein Passwort');
        $this->assertTrue($this->auth()->prepareStart());
        $password = (string) file_get_contents($this->dir . '/erster-login.txt');
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{4}-[A-Z2-7]{4}-[A-Z2-7]{4}$/', $password);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->dir . '/erster-login.txt')), -4));
        $this->auth()->prepareStart();
        $this->assertSame($password, file_get_contents($this->dir . '/erster-login.txt'), 'bleibt beim nächsten Aufruf gleich');

        $this->assertSame(Login::Failed, $this->auth()->attempt('admin', 'password', '', '1.1.1.1', self::NOW));
        $this->assertSame(Login::Failed, $this->auth()->attempt('alex', $password, '', '1.1.1.1', self::NOW));
        $this->assertSame(Login::Ok, $this->auth()->attempt('admin', $password, '', '1.1.1.1', self::NOW));

        $this->auth()->setup(self::USER, self::MAIL, self::PASSWORD);
        $this->assertFalse($this->auth()->isDefault());
        $this->assertFileDoesNotExist($this->dir . '/erster-login.txt');
        $this->assertFalse($this->auth()->prepareStart());
        $this->assertFileDoesNotExist($this->dir . '/erster-login.txt');
        $this->assertSame(Login::Failed, $this->auth()->attempt('admin', $password, '', '1.1.1.1', self::NOW));
    }

    public function testAnEmptyStartFileOpensNothingAndIsReplaced(): void
    {
        mkdir($this->dir);
        file_put_contents($this->dir . '/erster-login.txt', '');
        $this->assertSame(Login::Failed, $this->auth()->attempt('admin', '', '', '1.1.1.1', self::NOW));
        $this->auth()->prepareStart();
        $this->assertNotSame('', file_get_contents($this->dir . '/erster-login.txt'));
    }

    public function testStrangersCannotBlockTheFirstLogin(): void
    {
        $this->auth()->prepareStart();
        for ($i = 0; $i < 3; $i++) {
            $this->auth()->attempt('admin', 'password', '', '1.1.1.1', self::NOW);
        }
        $this->assertSame(Login::Blocked, $this->auth()->attempt('admin', 'password', '', '1.1.1.1', self::NOW));
        $this->assertSame(Login::Ok, $this->auth()->attempt('admin', (string) file_get_contents($this->dir . '/erster-login.txt'), '', '1.1.1.1', self::NOW));
    }

    // ---------- Bekannter Browser ----------

    public function testAKnownBrowserHasItsOwnCounter(): void
    {
        $this->assertNull($this->auth()->newDevice(), 'ohne eigenen Login gibt es keine bekannten Browser');
        $this->auth()->setup(self::USER, self::MAIL, self::PASSWORD);
        $device = (string) $this->auth()->newDevice();
        $key = $this->auth()->counter($device, '1.1.1.1');
        $this->assertNotSame('1.1.1.1', $key);
        $this->assertNotSame($key, $this->auth()->counter((string) $this->auth()->newDevice(), '1.1.1.1'));
        foreach (['', '.', 'abc', $device . '0', '0' . $device, str_repeat('0', 32) . strstr($device, '.')] as $forged) {
            $this->assertSame('1.1.1.1', $this->auth()->counter($forged, '1.1.1.1'), $forged);
        }

        $this->auth()->setup(self::USER, self::MAIL, 'ein-neues-passwort-456');
        $this->assertSame('1.1.1.1', $this->auth()->counter($device, '1.1.1.1'), 'ein neues Passwort vergisst alle Browser');
    }

    public function testABrokenLoginFileDoesNotReopenTheDefaultLogin(): void
    {
        $this->auth()->setup(self::USER, self::MAIL, self::PASSWORD);
        file_put_contents($this->dir . '/admin.json', 'kaputt');

        $this->assertFalse($this->auth()->isDefault());
        $this->assertSame(Login::Failed, $this->auth()->attempt('admin', 'password', '', '1.1.1.1', self::NOW));
    }

    public function testCheckPasswordConfirmsAndCountsFailures(): void
    {
        $this->auth()->setup(self::USER, self::MAIL, self::PASSWORD);
        $this->assertNull($this->auth()->checkPassword(self::PASSWORD, '1.1.1.1', self::NOW));
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('Das Passwort stimmt nicht.', $this->auth()->checkPassword('falsch', '1.1.1.1', self::NOW));
        }
        $this->assertStringContainsString('Zu viele Versuche', (string) $this->auth()->checkPassword(self::PASSWORD, '1.1.1.1', self::NOW));
    }

    // ---------- Passwort vergessen ----------

    public function testAForgottenPasswordIsResetWithACodeForTheRightNameOnly(): void
    {
        $this->auth()->setup(self::USER, self::MAIL, self::PASSWORD);
        $this->assertNull($this->auth()->requestReset('sam', '1.1.1.1', self::NOW));
        $code = (string) $this->auth()->requestReset(' ALEX@example.org', '1.1.1.1', self::NOW);
        $this->assertNotSame('', $code);
        $this->assertNull($this->auth()->pendingChange(self::NOW), 'getrennt von Änderungen im Dashboard');

        $this->assertNotSame([], $this->auth()->resetPassword('AAAA-AAAA-AAAA', 'ein-neues-passwort-456', '1.1.1.1', self::NOW));
        $this->assertNotSame([], $this->auth()->resetPassword($code, 'kurz', '1.1.1.1', self::NOW));
        $this->assertSame([], $this->auth()->resetPassword($code, 'ein-neues-passwort-456', '1.1.1.1', self::NOW), 'zu kurz verbraucht den Code nicht');
        $this->assertSame(Login::Ok, $this->auth()->attempt(self::USER, 'ein-neues-passwort-456', '', '1.1.1.1', self::NOW));
        $this->assertNotSame([], $this->auth()->resetPassword($code, 'noch-ein-passwort-789', '1.1.1.1', self::NOW), 'nur einmal');
    }

    public function testResetCodesExpireAndLeaveTwoFactorOn(): void
    {
        $this->setupWithSecret();
        $old = (string) $this->auth()->requestReset(self::USER, '1.1.1.1', self::NOW);
        $this->assertNotSame([], $this->auth()->resetPassword($old, 'ein-neues-passwort-456', '1.1.1.1', self::NOW + 901));
        $code = (string) $this->auth()->requestReset(self::USER, '1.1.1.1', self::NOW + 901);
        $this->assertSame([], $this->auth()->resetPassword($code, 'ein-neues-passwort-456', '1.1.1.1', self::NOW + 901));
        $this->assertTrue($this->auth()->totpEnabled());
        $this->assertSame(Login::Failed, $this->auth()->attempt(self::USER, 'ein-neues-passwort-456', '', '1.1.1.1', self::NOW + 901));
    }

    public function testResetMailsAreLimitedWithoutBlockingTheLogin(): void
    {
        $this->auth()->setup(self::USER, self::MAIL, self::PASSWORD);
        for ($i = 0; $i < 3; $i++) {
            $this->assertNotNull($this->auth()->requestReset(self::USER, "9.9.9.$i", self::NOW));
        }
        $this->assertNull($this->auth()->requestReset(self::USER, '8.8.8.8', self::NOW), 'Grenze gilt über alle Absender');
        $this->assertSame(Login::Ok, $this->auth()->attempt(self::USER, self::PASSWORD, '', '9.9.9.1', self::NOW));
    }

    public function testCodesRequestedByOthersDoNotCancelTheOwnOne(): void
    {
        $this->auth()->setup(self::USER, self::MAIL, self::PASSWORD);
        $own = (string) $this->auth()->requestReset(self::USER, '1.1.1.1', self::NOW);
        $other = (string) $this->auth()->requestReset(self::USER, '9.9.9.9', self::NOW + 1);
        $this->assertSame([], $this->auth()->resetPassword($own, 'ein-neues-passwort-456', '1.1.1.1', self::NOW + 2));
        $this->assertNotSame([], $this->auth()->resetPassword($other, 'noch-ein-passwort-789', '1.1.1.1', self::NOW + 2), 'danach gilt keiner mehr');
    }

    public function testOldCodesExpireEvenWhenNewOnesAreRequested(): void
    {
        $this->auth()->setup(self::USER, self::MAIL, self::PASSWORD);
        $old = (string) $this->auth()->requestReset(self::USER, '1.1.1.1', self::NOW);
        $this->auth()->requestReset(self::USER, '1.1.1.1', self::NOW + 600);
        $this->assertNotSame([], $this->auth()->resetPassword($old, 'ein-neues-passwort-456', '1.1.1.1', self::NOW + 901));
    }

    public function testAFreshCopyHasNothingToReset(): void
    {
        $this->assertNull($this->auth()->requestReset('admin', '1.1.1.1', self::NOW));
        $this->assertNotSame([], $this->auth()->resetPassword('AAAA-AAAA-AAAA', 'ein-neues-passwort-456', '1.1.1.1', self::NOW));
    }

    public function testALockedLoginDoesNotBlockTheResetAndIsOpenAgainAfterwards(): void
    {
        $this->auth()->setup(self::USER, self::MAIL, self::PASSWORD);
        for ($i = 0; $i < 3; $i++) {
            $this->auth()->attempt(self::USER, 'vergessen-' . $i, '', '1.1.1.1', self::NOW);
        }
        $this->assertSame(Login::Blocked, $this->auth()->attempt(self::USER, self::PASSWORD, '', '1.1.1.1', self::NOW));

        $code = (string) $this->auth()->requestReset(self::USER, '1.1.1.1', self::NOW);
        $before = $this->auth()->stamp();
        $this->assertSame([], $this->auth()->resetPassword($code, 'ein-neues-passwort-456', '1.1.1.1', self::NOW));
        $this->assertNotSame($before, $this->auth()->stamp(), 'alte Sitzungen enden');
        $this->assertSame(Login::Ok, $this->auth()->attempt(self::USER, 'ein-neues-passwort-456', '', '1.1.1.1', self::NOW));
    }

    public function testGuessingResetCodesIsThrottled(): void
    {
        $this->auth()->setup(self::USER, self::MAIL, self::PASSWORD);
        $code = (string) $this->auth()->requestReset(self::USER, '1.1.1.1', self::NOW);
        for ($i = 0; $i < 3; $i++) {
            $this->auth()->resetPassword('AAAA-AAAA-AAAA', 'ein-neues-passwort-456', '6.6.6.6', self::NOW);
        }

        $this->assertNotSame([], $this->auth()->resetPassword($code, 'ein-neues-passwort-456', '6.6.6.6', self::NOW), 'gesperrt, auch mit richtigem Code');
        $this->assertSame([], $this->auth()->resetPassword($code, 'ein-neues-passwort-456', '1.1.1.1', self::NOW), 'andere Adressen nicht');
    }
}
