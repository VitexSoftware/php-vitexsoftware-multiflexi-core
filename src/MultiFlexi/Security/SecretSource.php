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
 * Where a credential's secret material (e.g. a PKCS#12 certificate) comes from.
 *
 * Only privileged processes (executor, housekeeper - running as the multiflexi
 * user) are expected to fetch secrets. The web UI (www-data) must never need
 * them: it renders public metadata the privileged side stored in
 * credential_check (see CertificateInfo::toDetails()).
 *
 * Today the only implementation reads a file; an encrypted database field or a
 * secret manager (Vaultwarden, ...) can implement the same contract later
 * without changing the consumers.
 *
 * @no-named-arguments
 */
interface SecretSource
{
    /**
     * Raw secret content.
     *
     * @throws SecretUnavailableException when the secret is not configured, does not exist or this process may not read it
     */
    public function fetch(): string;

    /**
     * Human readable location of the secret, safe to log (never the secret itself).
     */
    public function describe(): string;
}
