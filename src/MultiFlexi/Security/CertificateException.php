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
 * A certificate blob could not be opened or parsed.
 *
 * @no-named-arguments
 */
class CertificateException extends \RuntimeException
{
    public const WRONG_PASSWORD = 1;
    public const UNPARSEABLE = 2;
    public const NO_CERTIFICATE = 3;
}
