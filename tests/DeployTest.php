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
        $this->assertMatchesRegularExpression('#php\|phtml\|phar#', $this->read('public/uploads/.htaccess'));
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
}
