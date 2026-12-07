<?php

declare(strict_types=1);

/**
 * This file is part of the MultiFlexi package
 *
 * https://multiflexi.eu/
 *
 * (c) Vítězslav Dvořák <http://vitexsoftware.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Test\MultiFlexi;

use MultiFlexi\Security\FileSecretSource;
use MultiFlexi\Security\SecretUnavailableException;
use PHPUnit\Framework\TestCase;

/**
 * @covers \MultiFlexi\Security\FileSecretSource
 */
class FileSecretSourceTest extends TestCase
{
    public function testReadsFile(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'mfsecret');
        file_put_contents($file, 'blob');

        try {
            $source = new FileSecretSource($file, [sys_get_temp_dir()]);
            $this->assertSame('blob', $source->fetch());
            $this->assertSame('file:'.$file, $source->describe());
        } finally {
            unlink($file);
        }
    }

    public function testEmptyPathIsNotConfigured(): void
    {
        $this->expectExceptionCode(SecretUnavailableException::NOT_CONFIGURED);
        (new FileSecretSource('', [sys_get_temp_dir()]))->fetch();
    }

    public function testMissingFile(): void
    {
        try {
            (new FileSecretSource(sys_get_temp_dir().'/nonexistent-secret.p12', [sys_get_temp_dir()]))->fetch();
            $this->fail('exception expected');
        } catch (SecretUnavailableException $exc) {
            $this->assertSame(SecretUnavailableException::NOT_FOUND, $exc->getCode());
            $this->assertFalse($exc->isAccessDenied());
        }
    }

    public function testUnreadableFileIsAccessDenied(): void
    {
        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root can read any file');
        }

        $file = tempnam(sys_get_temp_dir(), 'mfsecret');
        chmod($file, 0o000);

        try {
            (new FileSecretSource($file, [sys_get_temp_dir()]))->fetch();
            $this->fail('exception expected');
        } catch (SecretUnavailableException $exc) {
            $this->assertTrue($exc->isAccessDenied());
        } finally {
            chmod($file, 0o600);
            unlink($file);
        }
    }

    public function testOutsideAllowedDirsRevealsNothing(): void
    {
        $dir = sys_get_temp_dir().'/mfsecrets'.getmypid();
        @mkdir($dir);
        $link = $dir.'/escape.p12';
        @symlink('/etc/hostname', $link);

        try {
            foreach (['/etc/hostname', '/etc/no-such-file', $dir.'/../../etc/hostname', $link, 'relative/path.p12'] as $path) {
                try {
                    (new FileSecretSource($path, [$dir]))->fetch();
                    $this->fail('exception expected for '.$path);
                } catch (SecretUnavailableException $exc) {
                    $this->assertSame(SecretUnavailableException::NOT_ALLOWED, $exc->getCode(), $path);
                    $this->assertTrue($exc->isUndecidable());
                    $this->assertStringNotContainsString('exist', $exc->getMessage());
                }
            }
        } finally {
            @unlink($link);
            @rmdir($dir);
        }
    }

    public function testDefaultDirectory(): void
    {
        $this->assertContains(FileSecretSource::DEFAULT_DIRS, FileSecretSource::configuredDirs());
        $this->assertFalse((new FileSecretSource('/etc/passwd'))->isAllowed());
        $this->assertTrue((new FileSecretSource('/var/lib/multiflexi/secrets/x.p12'))->isAllowed());
    }
}
