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
 * Single source of truth for "is encryption at rest switched on?".
 */
class EncryptionState
{
    public const CONFIG_KEY = 'DATA_ENCRYPTION_ENABLED';

    /**
     * \Ease\Shared::cfg() returns the raw .env string, so "false" must not be
     * evaluated by plain PHP truthiness.
     */
    public static function isEnabled(): bool
    {
        return self::parse(\Ease\Shared::cfg(self::CONFIG_KEY, true));
    }

    public static function parse(mixed $raw): bool
    {
        return filter_var($raw, \FILTER_VALIDATE_BOOLEAN);
    }
}
