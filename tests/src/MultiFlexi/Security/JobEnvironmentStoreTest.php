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
use MultiFlexi\ConfigFieldWithHelper;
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
        $store = new JobEnvironmentStore($this->cipher, true);
        $this->assertSame('0', $store->open($store->seal(self::environment('0')))->getFieldByCode('PASS')->getValue());
        $this->assertSame('', $store->open($store->seal(self::environment('')))->getFieldByCode('PASS')->getValue());
    }

    public function testPlaintextLookingLikeEnvelopeIsStillSealed(): void
    {
        $store = new JobEnvironmentStore($this->cipher, true);
        $fake = $this->cipher->seal('other', 'PASS');
        $stored = $store->seal(self::environment($fake));

        $this->assertStringNotContainsString($fake, $stored);
        $this->assertSame($fake, $store->open($stored)->getFieldByCode('PASS')->getValue());
    }

    public function testEnvelopeInPlainFieldIsNeverDecrypted(): void
    {
        $sealed = $this->cipher->seal('stolen', 'LOGIN');
        $environment = (new ConfigFields('env'))->addField(new ConfigField('LOGIN', 'string', 'LOGIN', '', '', $sealed));
        $store = new JobEnvironmentStore($this->cipher, true);

        $this->assertSame($sealed, $store->open($store->seal($environment))->getFieldByCode('LOGIN')->getValue());
    }

    public function testSealedValueIsBoundToFieldAndKey(): void
    {
        $this->encryption->generateKey('credentials');
        $sealed = $this->cipher->seal('x', 'PASS');
        $foreign = (new SecretCipher($this->encryption, 'credentials'))->seal('x', 'PASS');
        $short = json_decode($sealed, true);
        $short['tag'] = base64_encode(substr(base64_decode($short['tag'], true), 0, 4));
        $rejected = 0;

        foreach ([[$sealed, 'OTHER'], [$foreign, 'PASS'], [json_encode($short), 'PASS'], ['{}', 'PASS'], ['plain', 'PASS']] as [$value, $context]) {
            try {
                $this->cipher->open($value, $context);
            } catch (\RuntimeException) {
                ++$rejected;
            }
        }

        $this->assertSame(5, $rejected);
        $this->assertSame('x', $this->cipher->open($sealed, 'PASS'));
    }

    public function testRotatedKeyStillOpensOldValues(): void
    {
        $sealed = $this->cipher->seal('old', 'PASS');
        $this->encryption->rotateKey(JobEnvironmentStore::KEY_NAME);

        $this->assertSame('old', $this->cipher->open($sealed, 'PASS'));
    }

    public function testDefaultValueAndHelperDataAreNotStoredInPlaintext(): void
    {
        $field = new ConfigFieldWithHelper('PASS', 'password', 'PASS', '', '', 's3cret');
        $field->setDefaultValue('d3fault');
        $field->setDataValue('value', 'h3lper');
        $store = new JobEnvironmentStore($this->cipher, true);
        $stored = $store->seal((new ConfigFields('env'))->addField($field));

        foreach (['s3cret', 'd3fault', 'h3lper'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }

        $this->assertSame('d3fault', $store->open($stored)->getFieldByCode('PASS')->getDefaultValue());
        $this->assertSame('d3fault', $field->getDefaultValue());
    }

    public function testMacroExpandedValueBecomesSecret(): void
    {
        $environment = self::environment()->addField(new ConfigField('URL', 'string', 'URL', '', '', 'https://{LOGIN}:{PASS}@host'));
        $environment->addField(new ConfigField('GREETING', 'string', 'GREETING', '', '', 'hi {LOGIN}'));
        $environment->applyMacros();

        $this->assertSame('https://admin:s3cret@host', $environment->getFieldByCode('URL')->getValue());
        $this->assertTrue($environment->getFieldByCode('URL')->isRedactable());
        $this->assertFalse($environment->getFieldByCode('GREETING')->isRedactable());
        $this->assertStringNotContainsString('s3cret', (new JobEnvironmentStore($this->cipher, true))->seal($environment));
    }

    public function testRedactedMasksSecretInsideOtherValue(): void
    {
        $environment = self::environment()->addField(new ConfigField('CMD', 'string', 'CMD', '', '', '--pass=s3cret'));
        $values = JobEnvironmentStore::redacted((new JobEnvironmentStore($this->cipher, false))->seal($environment));

        $this->assertSame(JobEnvironmentStore::MASK, $values['CMD']);
    }

    public function testSecretEmbeddedInPlainFieldIsSealed(): void
    {
        $environment = self::environment()->addField(new ConfigField('CMD', 'string', 'CMD', '', '', '--pass=s3cret'));
        $store = new JobEnvironmentStore($this->cipher, true);
        $stored = $store->seal($environment);

        $this->assertStringNotContainsString('s3cret', $stored);
        $this->assertSame(JobEnvironmentStore::MASK, JobEnvironmentStore::redacted($stored)['CMD']);
        $this->assertSame('--pass=s3cret', $store->open($stored)->getFieldByCode('CMD')->getValue());
        $this->assertFalse($environment->getFieldByCode('CMD')->isRedactable());
    }

    public function testMasterKeyIsNeverStored(): void
    {
        $environment = self::environment()->addField(new ConfigField('ENCRYPTION_MASTER_KEY', 'string', '', '', '', 'm4ster'));

        foreach ([true, false] as $encrypt) {
            $this->assertStringNotContainsString('m4ster', (new JobEnvironmentStore($this->cipher, $encrypt))->seal($environment));
        }
    }

    public function testMasterKeyFromOldRowIsDropped(): void
    {
        $old = serialize(self::environment()->addField(new ConfigField('ENCRYPTION_MASTER_KEY', 'string', '', '', '', 'm4ster')));

        $this->assertArrayNotHasKey('ENCRYPTION_MASTER_KEY', JobEnvironmentStore::redacted($old));
        $this->assertNull((new JobEnvironmentStore($this->cipher, true))->open($old)->getFieldByCode('ENCRYPTION_MASTER_KEY'));
    }

    public function testForeignObjectsAreRejected(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        (new JobEnvironmentStore($this->cipher, true))->open(serialize(new \ArrayObject()));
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
