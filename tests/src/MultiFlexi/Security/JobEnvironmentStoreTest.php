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

namespace Test\MultiFlexi\Security;

use MultiFlexi\ConfigField;
use MultiFlexi\ConfigFields;
use MultiFlexi\Security\DataEncryption;
use MultiFlexi\Security\EncryptionState;
use MultiFlexi\Security\JobEnvironmentStore;
use MultiFlexi\Security\SecretCipher;
use PHPUnit\Framework\TestCase;

/**
 * Keys live in a temporary table (in-memory SQLite, or the test MySQL when
 * the SQLite driver is missing); no persistent table is touched.
 */
class JobEnvironmentStoreTest extends TestCase
{
    private DataEncryption $encryption;
    private SecretCipher $cipher;

    protected function setUp(): void
    {
        putenv('ENCRYPTION_MASTER_KEY='.str_repeat('k', 32));
        $pdo = self::keyDatabase();
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TEMPORARY TABLE test_encryption_keys (id INTEGER PRIMARY KEY '.self::autoIncrement($pdo).', key_name VARCHAR(50), version INTEGER, key_data TEXT, algorithm VARCHAR(50), created_at VARCHAR(30), rotated_at VARCHAR(30), is_active BOOLEAN)');
        $this->encryption = new DataEncryption($pdo, 'test_encryption_keys');
        $this->encryption->generateKey(JobEnvironmentStore::KEY_NAME);
        $this->cipher = new SecretCipher($this->encryption, JobEnvironmentStore::KEY_NAME);
    }

    protected function tearDown(): void
    {
        putenv('ENCRYPTION_MASTER_KEY');
    }

    private static function keyDatabase(): \PDO
    {
        if (\in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            return new \PDO('sqlite::memory:');
        }

        return new \PDO(
            'mysql:host='.\Ease\Shared::cfg('DB_HOST').';dbname='.\Ease\Shared::cfg('DB_DATABASE'),
            (string) \Ease\Shared::cfg('DB_USERNAME'),
            (string) \Ease\Shared::cfg('DB_PASSWORD'),
        );
    }

    private static function autoIncrement(\PDO $pdo): string
    {
        return $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'AUTO_INCREMENT' : '';
    }

    private static function environment(string $password = 's3cret'): ConfigFields
    {
        return (new ConfigFields('env'))
            ->addField(new ConfigField('LOGIN', 'string', 'LOGIN', '', '', 'admin'))
            ->addField(new ConfigField('PASS', 'password', 'PASS', '', '', $password));
    }

    public function testFalseStringMeansDisabled(): void
    {
        $this->assertFalse(EncryptionState::parse('false'));
        $this->assertFalse(EncryptionState::parse('0'));
        $this->assertTrue(EncryptionState::parse('true'));
        $this->assertTrue(EncryptionState::parse(true));
    }

    public function testSealedRoundTripKeepsOriginalUsable(): void
    {
        $store = new JobEnvironmentStore($this->cipher, true);
        $environment = self::environment();
        $stored = $store->seal($environment);

        $this->assertStringNotContainsString('s3cret', $stored);
        $this->assertStringContainsString('admin', $stored);
        $this->assertSame('s3cret', $environment->getFieldByCode('PASS')->getValue());
        $this->assertSame('s3cret', $store->open($stored)->getFieldByCode('PASS')->getValue());
    }

    public function testDisabledStoresPlaintextButStillReadsSealed(): void
    {
        $sealed = (new JobEnvironmentStore($this->cipher, true))->seal(self::environment());
        $off = new JobEnvironmentStore($this->cipher, false);

        $this->assertStringContainsString('s3cret', $off->seal(self::environment()));
        $this->assertSame('s3cret', $off->open($sealed)->getFieldByCode('PASS')->getValue());
    }

    public function testZeroAndEmptyValues(): void
    {
        $this->assertSame('0', $this->cipher->open($this->cipher->seal('0')));
        $this->assertSame('', $this->cipher->seal(''));
        $this->assertNull($this->cipher->seal(null));
    }

    public function testSealIsIdempotentAndPrefixedPlaintextSurvives(): void
    {
        $once = $this->cipher->seal('abc');
        $this->assertSame($once, $this->cipher->seal($once));

        $odd = SecretCipher::PREFIX.'not an envelope';
        $this->assertSame($odd, $this->cipher->open($odd));
        $this->assertSame($odd, $this->cipher->open($this->cipher->seal($odd)));
    }

    public function testRotatedKeyStillOpensOldValues(): void
    {
        $sealed = $this->cipher->seal('old');
        $this->encryption->rotateKey(JobEnvironmentStore::KEY_NAME);

        $this->assertSame('old', $this->cipher->open($sealed));
    }

    public function testMissingKeyFailsInsteadOfStoringPlaintext(): void
    {
        $this->expectException(\RuntimeException::class);
        (new JobEnvironmentStore(new SecretCipher($this->encryption, 'missing'), true))->seal(self::environment());
    }

    public function testRedactedNeverShowsSecrets(): void
    {
        foreach ([true, false] as $encrypt) {
            $values = JobEnvironmentStore::redacted((new JobEnvironmentStore($this->cipher, $encrypt))->seal(self::environment()));
            $this->assertSame(['LOGIN' => 'admin', 'PASS' => '***REDACTED***'], $values);
        }
    }

    public function testSecretFlagIsRaisedWhenPlainFieldTakesSecretOver(): void
    {
        $fields = (new ConfigFields('env'))
            ->addField(new ConfigField('PASS', 'string', 'PASS', '', '', 'x'))
            ->addField(new ConfigField('PASS', 'password', 'PASS', '', '', 'y'));

        $this->assertTrue($fields->getFieldByCode('PASS')->isRedactable());
    }
}
