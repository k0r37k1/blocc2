<?php

declare(strict_types=1);

namespace Blocc\Tests;

use PHPUnit\Framework\TestCase;

/** Die Apache-Dateien lassen sich hier nicht ausführen; geprüft wird, dass die Regeln, auf die sich der Betrieb verlässt, drinstehen. */
final class DeployTest extends TestCase
{
    private function read(string $file): string
    {
        $path = __DIR__ . '/../' . $file;
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    public function testPublicSendsEverythingThatIsNoFileToIndexPhpAndHidesDotfiles(): void
    {
        $htaccess = $this->read('public/.htaccess');

        $this->assertStringContainsString('RewriteRule ^ index.php [L]', $htaccess);
        $this->assertStringContainsString('!-f', $htaccess);
        $this->assertStringContainsString('Options -Indexes', $htaccess);
        $this->assertMatchesRegularExpression('#FilesMatch "\^\\\\\."#', $htaccess);
    }

    public function testTheFrontControllerHandsTheDraftPreviewToTheAdmin(): void
    {
        $this->assertMatchesRegularExpression('#new AdminController\(.*preview: .*->preview\(#s', $this->read('public/index.php'), 'sonst liefert /admin/vorschau/… immer 404');
    }

    public function testTheBackupContainsTheCommentsAndFormsFromOtherSitesAreIgnored(): void
    {
        $index = $this->read('public/index.php');

        $this->assertStringContainsString("'content/comments' => ", $index);
        $this->assertStringContainsString('HTTP_SEC_FETCH_SITE', $index);
    }

    public function testUploadsNeverRunCode(): void
    {
        $this->assertSame(1, preg_match('#<FilesMatch "(.+)">#', $this->read('public/uploads/.htaccess'), $m));
        foreach (['x.php', 'x.PHP', 'x.php5', 'x.pht', 'x.phtml', 'x.phar', 'x.php.webp', 'x.html', '.htaccess', '.user.ini'] as $bad) {
            $this->assertMatchesRegularExpression("~$m[1]~", $bad);
        }
        foreach (['bild-800.webp', 'php.webp', 'mein-html-bild.png'] as $good) {
            $this->assertDoesNotMatchRegularExpression("~$m[1]~", $good);
        }
    }

    public function testTheUploadRulesInTheProgramAreTheShippedOnes(): void
    {
        $this->assertSame($this->read('public/uploads/.htaccess'), \Blocc\Models\Security::UPLOADS);
    }

    public function testEveryPublicRequestPassesTheShieldAndErrorsAreReported(): void
    {
        $index = $this->read('public/index.php');
        foreach (['$security->guard(', '$security->daily(', '$security->deliver(', '$security->error(', 'register_shutdown_function(', 'fastcgi_finish_request'] as $call) {
            $this->assertStringContainsString($call, $index);
        }
    }

    public function testThePhpVersionAndTheKnownBrowserAreHandledByTheFrontController(): void
    {
        $index = $this->read('public/index.php');
        $this->assertStringContainsString("header_remove('X-Powered-By')", $index);
        $this->assertMatchesRegularExpression('#device: .*blocc2_device#', $index);
        $this->assertStringContainsString("setcookie('blocc2_device'", $index);
    }

    public function testHostsWithTheProjectFolderAsRootAreForwardedIntoPublic(): void
    {
        $htaccess = $this->read('.htaccess');

        $this->assertStringContainsString('RewriteRule ^(.*)$ public/$1 [L]', $htaccess);
        $this->assertStringContainsString('!^/public/', $htaccess);
    }

    public function testTextFilesAreCompressedAndAssetsAreCachedLongWhenVersionedAndBrieflyOtherwise(): void
    {
        $htaccess = $this->read('public/.htaccess');

        $this->assertMatchesRegularExpression('#AddOutputFilterByType DEFLATE[^\n]*text/html[^\n]*text/css[^\n]*javascript[^\n]*svg#', $htaccess);
        $this->assertStringContainsString('immutable', $htaccess);
        $this->assertMatchesRegularExpression('#QUERY_STRING.*v=#', $htaccess);
        $this->assertStringContainsString('max-age=31536000', $htaccess);
        $this->assertMatchesRegularExpression('#max-age=(3600|86400)#', $htaccess, 'ohne ?v= nur kurz, damit Änderungen ankommen');
        $this->assertStringContainsString('max-age=2592000', $this->read('public/uploads/.htaccess'));
    }

    public function testThePackageKeepsTheColorsForCodeBlocks(): void
    {
        $this->assertGreaterThan(0, preg_match_all('#Theme::(\w+)#', $this->read('app/Views/Markdown.php'), $m));
        foreach ($m[1] as $theme) {
            $file = constant(\Phiki\Theme\Theme::class . "::$theme")->value . '.json';
            $this->assertStringContainsString("'$file'", $this->read('bin/slim-vendor'), 'sonst endet im Paket jeder Beitrag mit Code in einem Fehler');
        }
    }
}
