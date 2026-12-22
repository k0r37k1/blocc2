<?php declare(strict_types=1);

namespace Blocc\Tests;

use Blocc\Core\Upload;
use PHPUnit\Framework\TestCase;

final class UploadTest extends TestCase
{
    public function testKeepsGoodFilesMarksFailedOnesAndDropsTheRest(): void
    {
        $file = fn (string $tmp, int $error): array => ['tmp_name' => $tmp, 'name' => 'a.png', 'error' => $error];
        $files = Upload::fromFiles([
            'gut' => $file('/tmp/gut', UPLOAD_ERR_OK),
            'gross' => $file('', UPLOAD_ERR_INI_SIZE),
            'halb' => $file('', UPLOAD_ERR_PARTIAL),
            'leer' => $file('', UPLOAD_ERR_NO_FILE),
            'untergeschoben' => $file('/etc/passwd', UPLOAD_ERR_OK),
            'mehrere' => ['tmp_name' => ['/tmp/gut'], 'name' => ['a.png'], 'error' => [UPLOAD_ERR_OK]],
        ], fn (string $path): bool => $path === '/tmp/gut');

        $this->assertSame([
            'gut' => ['tmp_name' => '/tmp/gut', 'name' => 'a.png'],
            'gross' => ['tmp_name' => '', 'name' => 'a.png'],
            'halb' => ['tmp_name' => '', 'name' => 'a.png'],
        ], $files);
    }
}
