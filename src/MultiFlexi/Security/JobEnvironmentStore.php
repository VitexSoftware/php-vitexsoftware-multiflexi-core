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

use MultiFlexi\ConfigField;
use MultiFlexi\ConfigFields;
use MultiFlexi\ConfigFieldWithHelper;

/**
 * The only place converting a job environment to and from its stored form.
 */
class JobEnvironmentStore
{
    public const KEY_NAME = 'job_env';
    public const MASK = '***REDACTED***';

    /**
     * Shorter secrets are not searched for inside other values: they would
     * match nearly anything.
     */
    private const MIN_SEARCHED_SECRET = 4;

    /**
     * Never stored: the key must not lie next to what it protects.
     */
    private const FORBIDDEN = ['ENCRYPTION_MASTER_KEY', 'MULTIFLEXI_MASTER_KEY'];
    private const ALLOWED_CLASSES = [ConfigFields::class, ConfigField::class, ConfigFieldWithHelper::class];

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
        // Rebuilt as a plain container: subclasses may hold whole Credential objects.
        $stored = new ConfigFields($environment->getName());
        $secrets = self::secrets($environment);

        foreach ($environment->getFields() as $field) {
            if (\in_array($field->getCode(), self::FORBIDDEN, true)) {
                continue;
            }

            $copy = clone $field;

            // Once sealed, the secret is no longer known to redacted(): a field
            // embedding it has to be recognised now.
            if (self::containsAny($copy, $secrets)) {
                $copy->setSecret(true);
            }

            if ($this->encrypt && $copy->isRedactable()) {
                $this->sealField($copy);
            }

            $stored->addField($copy);
        }

        return serialize($stored);
    }

    /**
     * @throws \RuntimeException         when a sealed value cannot be decrypted
     * @throws \UnexpectedValueException when the stored data is not an environment
     */
    public function open(string $stored): ConfigFields
    {
        $environment = self::load($stored);

        foreach ($environment->getFields() as $field) {
            if ($field->isSealed()) {
                $this->openField($field);
            }
        }

        return $environment;
    }

    /**
     * Environment for display only; never touches the encryption key.
     *
     * @return array<string, string>
     */
    public static function redacted(string $stored): array
    {
        $environment = self::load($stored);
        $values = [];

        foreach ($environment->getFields() as $code => $field) {
            $values[$code] = self::mask(self::display($field), $environment);
        }

        return $values;
    }

    /**
     * Value of a single field safe for display.
     */
    public static function display(ConfigField $field): string
    {
        $value = (string) $field->getValue();

        return $value !== '' && ($field->isRedactable() || $field->isSealed()) ? self::MASK : $value;
    }

    /**
     * Mask plaintext secrets of the environment occurring inside a text.
     */
    public static function mask(string $text, ConfigFields $environment): string
    {
        $secrets = self::secrets($environment);

        return str_replace($secrets, self::MASK, $text);
    }

    /**
     * Plaintext secrets worth searching for, longest first so that a secret
     * containing another one is masked whole.
     *
     * @return array<string>
     */
    private static function secrets(ConfigFields $environment): array
    {
        $secrets = [];

        foreach ($environment->getFields() as $field) {
            if (!$field->isRedactable() || $field->isSealed()) {
                continue;
            }

            foreach ([(string) $field->getValue(), (string) $field->getDefaultValue()] as $value) {
                if (\strlen($value) >= self::MIN_SEARCHED_SECRET) {
                    $secrets[] = $value;
                    // Job::getCmdParams() escapes spaces this way
                    $secrets[] = str_replace(' ', '\\ ', $value);
                }
            }
        }

        usort($secrets, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));

        return $secrets;
    }

    /**
     * @param array<string> $secrets
     */
    private static function containsAny(ConfigField $field, array $secrets): bool
    {
        foreach ($secrets as $secret) {
            if (str_contains((string) $field->getValue(), $secret) || str_contains((string) $field->getDefaultValue(), $secret)) {
                return true;
            }
        }

        return false;
    }

    private function sealField(ConfigField $field): void
    {
        $value = $field->getValue();
        $default = $field->getDefaultValue();
        $code = $field->getCode();

        $field->setValue($value === null || $value === '' ? $value : $this->cipher->seal($value, $code));
        $field->setDefaultValue($default === null || $default === '' ? $default : $this->cipher->seal($default, $code));

        if ($field instanceof ConfigFieldWithHelper) {
            $field->data = [];
        }

        $field->setSealed(true);
    }

    private function openField(ConfigField $field): void
    {
        $value = $field->getValue();
        $default = $field->getDefaultValue();
        $code = $field->getCode();

        $field->setValue($value === null || $value === '' ? $value : $this->cipher->open($value, $code));
        $field->setDefaultValue($default === null || $default === '' ? $default : $this->cipher->open($default, $code));
        $field->setSealed(false);
    }

    private static function load(string $stored): ConfigFields
    {
        $environment = @unserialize($stored, ['allowed_classes' => self::ALLOWED_CLASSES]);

        if (!$environment instanceof ConfigFields) {
            throw new \UnexpectedValueException('Stored job environment is not a ConfigFields object');
        }

        foreach ($environment->getFields() as $field) {
            if (!$field instanceof ConfigField) {
                throw new \UnexpectedValueException('Unexpected object in stored job environment');
            }
        }

        return self::withoutForbidden($environment);
    }

    /**
     * Rows stored by older versions may still contain the master key.
     */
    private static function withoutForbidden(ConfigFields $environment): ConfigFields
    {
        $clean = new ConfigFields($environment->getName());

        foreach ($environment->getFields() as $code => $field) {
            if (!\in_array($field->getCode(), self::FORBIDDEN, true) && !\in_array($code, self::FORBIDDEN, true)) {
                $clean->addField($field);
            }
        }

        return $clean;
    }
}
