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
 * Seals single values under one named key, bound to a context (field code).
 *
 * Whether a stored value is sealed must be tracked by the caller, never
 * guessed from the value itself: a user supplied plaintext may look like
 * anything, including an envelope.
 */
class SecretCipher
{
    private const ENVELOPE_KEYS = ['ciphertext', 'iv', 'tag', 'algorithm', 'key_name', 'key_version'];

    public function __construct(
        private readonly DataEncryption $encryption,
        private readonly string $keyName,
    ) {
    }

    /**
     * @param string $context must be passed unchanged to open()
     */
    public function seal(string $value, string $context): string
    {
        // The context is part of the authenticated plaintext; it also keeps
        // the input non-empty() for values such as "0".
        return json_encode($this->encryption->encrypt(self::marker($context).$value, $this->keyName), \JSON_THROW_ON_ERROR);
    }

    /**
     * @throws \RuntimeException when the value was not sealed by this key and context
     */
    public function open(string $sealed, string $context): string
    {
        $envelope = json_decode($sealed, true);

        if (!\is_array($envelope) || array_diff(self::ENVELOPE_KEYS, array_keys($envelope)) !== []) {
            throw new \RuntimeException('Malformed sealed value');
        }

        if ($envelope['key_name'] !== $this->keyName || $envelope['algorithm'] !== DataEncryption::ALGORITHM_AES_256_GCM) {
            throw new \RuntimeException('Sealed value belongs to a different key or algorithm');
        }

        // OpenSSL accepts truncated GCM tags, which makes forgery feasible.
        if (\strlen((string) base64_decode((string) $envelope['tag'], true)) !== 16) {
            throw new \RuntimeException('Malformed sealed value');
        }

        $plain = $this->encryption->decrypt($envelope);
        $marker = self::marker($context);

        if (!str_starts_with($plain, $marker)) {
            throw new \RuntimeException('Sealed value belongs to a different context');
        }

        return substr($plain, \strlen($marker));
    }

    private static function marker(string $context): string
    {
        return $context."\0";
    }
}
