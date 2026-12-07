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
 * Secret stored in a file on the local filesystem (e.g. CERT_FILE).
 *
 * @no-named-arguments
 */
final class FileSecretSource implements SecretSource
{
    public function __construct(private readonly string $path)
    {
    }

    #[\Override]
    public function fetch(): string
    {
        if ($this->path === '') {
            throw new SecretUnavailableException(_('Secret file path is not set'), SecretUnavailableException::NOT_CONFIGURED);
        }

        if (!file_exists($this->path)) {
            throw new SecretUnavailableException(sprintf(_('Secret file %s does not exist'), $this->path), SecretUnavailableException::NOT_FOUND);
        }

        if (!is_readable($this->path)) {
            throw new SecretUnavailableException(sprintf(_('Secret file %s is not readable by user %s'), $this->path, self::processUser()), SecretUnavailableException::ACCESS_DENIED);
        }

        $content = @file_get_contents($this->path);

        if ($content === false) {
            throw new SecretUnavailableException(sprintf(_('Secret file %s is not readable by user %s'), $this->path, self::processUser()), SecretUnavailableException::ACCESS_DENIED);
        }

        return $content;
    }

    #[\Override]
    public function describe(): string
    {
        return 'file:'.$this->path;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    private static function processUser(): string
    {
        if (\function_exists('posix_geteuid') && \function_exists('posix_getpwuid')) {
            $info = posix_getpwuid(posix_geteuid());

            if (\is_array($info) && isset($info['name'])) {
                return (string) $info['name'];
            }
        }

        return (string) get_current_user();
    }
}
