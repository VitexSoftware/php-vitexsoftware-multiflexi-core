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
            $source = new FileSecretSource($file);
            $this->assertSame('blob', $source->fetch());
            $this->assertSame('file:'.$file, $source->describe());
        } finally {
            unlink($file);
        }
    }

    public function testEmptyPathIsNotConfigured(): void
    {
        $this->expectExceptionCode(SecretUnavailableException::NOT_CONFIGURED);
        (new FileSecretSource(''))->fetch();
    }

    public function testMissingFile(): void
    {
        try {
            (new FileSecretSource('/nonexistent/secret.p12'))->fetch();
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
            (new FileSecretSource($file))->fetch();
            $this->fail('exception expected');
        } catch (SecretUnavailableException $exc) {
            $this->assertTrue($exc->isAccessDenied());
        } finally {
            chmod($file, 0o600);
            unlink($file);
        }
    }
}
