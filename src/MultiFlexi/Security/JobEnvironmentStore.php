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

namespace MultiFlexi\Security;

use MultiFlexi\ConfigFields;

/**
 * The only place converting a job environment to and from its stored form.
 */
class JobEnvironmentStore
{
    public const KEY_NAME = 'job_env';

    public function __construct(
        private readonly SecretCipher $cipher,
        private readonly bool $encrypt,
    ) {
    }

    /**
     * Serialize an environment, sealing redactable values when encryption is
     * on. The given object is left untouched: it stays usable for execution.
     */
    public function seal(ConfigFields $environment): string
    {
        $stored = self::copy($environment);

        if ($this->encrypt) {
            foreach ($stored->getFields() as $field) {
                if ($field->isRedactable()) {
                    $field->setValue($this->cipher->seal($field->getValue()));
                }
            }
        }

        return serialize($stored);
    }

    /**
     * @throws \RuntimeException when a sealed value cannot be decrypted
     */
    public function open(string $stored): ConfigFields
    {
        $environment = unserialize($stored);

        if (!$environment instanceof ConfigFields) {
            throw new \UnexpectedValueException('Stored job environment is not a ConfigFields object');
        }

        foreach ($environment->getFields() as $field) {
            if (SecretCipher::isSealed($field->getValue())) {
                $field->setValue($this->cipher->open($field->getValue()));
            }
        }

        return $environment;
    }

    /**
     * Environment for display only; never touches the encryption key.
     *
     * @return array<string, string>
     */
    public static function redacted(string $stored, string $mask = '***REDACTED***'): array
    {
        $environment = unserialize($stored);
        $values = [];

        if ($environment instanceof ConfigFields) {
            foreach ($environment->getFields() as $code => $field) {
                $value = (string) $field->getValue();
                $hide = $value !== '' && ($field->isRedactable() || SecretCipher::isSealed($value));
                $values[$code] = $hide ? $mask : $value;
            }
        }

        return $values;
    }

    private static function copy(ConfigFields $environment): ConfigFields
    {
        return unserialize(serialize($environment));
    }
}
