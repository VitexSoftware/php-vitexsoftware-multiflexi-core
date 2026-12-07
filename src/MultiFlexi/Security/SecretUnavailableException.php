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
 * The secret could not be obtained by this process.
 *
 * The code tells callers whether the credential itself is wrong
 * (NOT_CONFIGURED, NOT_FOUND) or only this process lacks access
 * (ACCESS_DENIED) - e.g. the web UI running as www-data while the secret
 * belongs to the multiflexi user. ACCESS_DENIED must not be reported as a
 * broken credential.
 *
 * @no-named-arguments
 */
class SecretUnavailableException extends \RuntimeException
{
    public const NOT_CONFIGURED = 1;
    public const NOT_FOUND = 2;
    public const ACCESS_DENIED = 3;

    public function isAccessDenied(): bool
    {
        return $this->getCode() === self::ACCESS_DENIED;
    }
}
