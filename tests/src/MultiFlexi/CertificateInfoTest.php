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

use MultiFlexi\Security\CertificateException;
use MultiFlexi\Security\CertificateInfo;
use PHPUnit\Framework\TestCase;

/**
 * @covers \MultiFlexi\Security\CertificateInfo
 */
class CertificateInfoTest extends TestCase
{
    private static string $p12 = '';
    private static string $pem = '';

    public static function setUpBeforeClass(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'Test Client', 'organizationName' => 'Test s.r.o.', 'countryName' => 'CZ'], $key);
        $cert = openssl_csr_sign($csr, null, $key, 30, [], 4660);
        openssl_x509_export($cert, $pem);
        openssl_pkcs12_export($cert, $p12, $key, 'secret');
        self::$pem = $pem;
        self::$p12 = $p12;
    }

    public function testPkcs12Metadata(): void
    {
        $info = CertificateInfo::fromBlob(self::$p12, 'secret');

        $this->assertSame('Test Client', $info->subject['CN']);
        $this->assertSame('Test s.r.o.', $info->subject['O']);
        $this->assertSame('4660', $info->serialDec);
        $this->assertSame('1234', $info->serialHex);
        $this->assertFalse($info->isExpired());
        $this->assertGreaterThanOrEqual(29, $info->daysRemaining());
        $this->assertSame(3, $info->version);
    }

    public function testPemMetadata(): void
    {
        $info = CertificateInfo::fromBlob(self::$pem);

        $this->assertSame('Test Client', $info->subject['CN']);
    }

    public function testWrongPassword(): void
    {
        $this->expectException(CertificateException::class);
        $this->expectExceptionCode(CertificateException::WRONG_PASSWORD);

        CertificateInfo::fromPkcs12(self::$p12, 'wrong');
    }

    public function testGarbage(): void
    {
        $this->expectException(CertificateException::class);

        CertificateInfo::fromBlob('not a certificate', 'x');
    }

    public function testDetailsRoundTripHoldsNoSecrets(): void
    {
        $info = CertificateInfo::fromBlob(self::$p12, 'secret');
        $details = $info->toDetails();

        foreach ($details as $key => $value) {
            $this->assertTrue(CertificateInfo::isDetailKey($key));
            $this->assertIsString($value);
            $this->assertStringNotContainsString('PRIVATE KEY', $value);
            $this->assertStringNotContainsString('secret', $value);
        }

        $restored = CertificateInfo::fromDetails($details);
        $this->assertNotNull($restored);
        $this->assertSame($details, $restored->toDetails());
        $this->assertSame($info->validTo, $restored->validTo);
        $this->assertNull(CertificateInfo::fromDetails(['host' => 'x']));
    }

    public function testExpiryHelpers(): void
    {
        $info = new CertificateInfo([], [], '01', '1', 1000, 1000 + 10 * 86400);

        $this->assertTrue($info->isNotYetValid(999));
        $this->assertTrue($info->isExpired(1000 + 10 * 86400 + 1));
        $this->assertSame(5, $info->daysRemaining(1000 + 5 * 86400));
        $this->assertSame(50, $info->remainingPercent(1000 + 5 * 86400));
    }
}
