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

/**
 * Seals single values into self-describing strings.
 *
 * Reading never depends on whether encryption is enabled: a sealed value is
 * recognised by its prefix, anything else is plaintext. Both forms can
 * therefore coexist while data is being converted.
 */
class SecretCipher
{
    public const PREFIX = 'mfenc:v1:';

    public function __construct(
        private readonly DataEncryption $encryption,
        private readonly string $keyName,
    ) {
    }

    public static function isSealed(?string $value): bool
    {
        return $value !== null && str_starts_with($value, self::PREFIX);
    }

    /**
     * Encrypt a value; empty and already sealed values are returned as they are.
     */
    public function seal(?string $value): ?string
    {
        if ($value === null || $value === '' || $this->isOwnEnvelope($value)) {
            return $value;
        }

        // DataEncryption::encrypt() rejects everything empty() considers empty,
        // including the legitimate value "0" - hence the one character marker.
        $envelope = $this->encryption->encrypt('='.$value, $this->keyName);

        return self::PREFIX.base64_encode(json_encode($envelope, \JSON_THROW_ON_ERROR));
    }

    /**
     * @throws \RuntimeException when a sealed value cannot be decrypted
     */
    public function open(?string $value): ?string
    {
        if (!$this->isOwnEnvelope($value)) {
            return $value;
        }

        return substr($this->encryption->decrypt(self::envelope((string) $value)), 1);
    }

    /**
     * A user supplied secret may start with the prefix by coincidence;
     * only a well formed envelope counts as sealed.
     */
    private function isOwnEnvelope(?string $value): bool
    {
        return self::isSealed($value) && self::envelope((string) $value) !== null;
    }

    private static function envelope(string $value): ?array
    {
        $json = base64_decode(substr($value, \strlen(self::PREFIX)), true);
        $envelope = $json === false ? null : json_decode($json, true);

        return \is_array($envelope) && isset($envelope['key_name'], $envelope['key_version']) ? $envelope : null;
    }
}
