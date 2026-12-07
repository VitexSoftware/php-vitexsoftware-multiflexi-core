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
 * The path is user-editable (credential form) while the reader is privileged
 * (multiflexi user), so only files inside the allowed directories are read;
 * for anything else the caller learns nothing - not even whether it exists.
 *
 * @no-named-arguments
 */
final class FileSecretSource implements SecretSource
{
    public const DEFAULT_DIRS = '/var/lib/multiflexi/secrets';

    /**
     * @var list<string>
     */
    private array $allowedDirs;

    /**
     * @param null|list<string> $allowedDirs directories secrets may be read from;
     *                                       null = MULTIFLEXI_SECRETS_DIRS (colon separated),
     *                                       default /var/lib/multiflexi/secrets
     */
    public function __construct(private readonly string $path, ?array $allowedDirs = null)
    {
        $this->allowedDirs = $allowedDirs ?? self::configuredDirs();
    }

    /**
     * @return list<string>
     */
    public static function configuredDirs(): array
    {
        $configured = (string) (\Ease\Shared::cfg('MULTIFLEXI_SECRETS_DIRS', '') ?: self::DEFAULT_DIRS);

        return array_values(array_filter(array_map('trim', explode(':', $configured)), static fn (string $dir): bool => $dir !== ''));
    }

    #[\Override]
    public function fetch(): string
    {
        if ($this->path === '') {
            throw new SecretUnavailableException(_('Secret file path is not set'), SecretUnavailableException::NOT_CONFIGURED);
        }

        if (!$this->isAllowed()) {
            throw new SecretUnavailableException(sprintf(_('Secret file is outside the allowed directories (%s)'), implode(', ', $this->allowedDirs)), SecretUnavailableException::NOT_ALLOWED);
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

    /**
     * Whether the path (symlinks resolved) lies inside an allowed directory.
     */
    public function isAllowed(): bool
    {
        $real = realpath($this->path);
        // A missing file is judged by its lexical location, so "not found" is
        // only ever reported inside the allowed directories.
        $candidate = $real !== false ? $real : self::normalize($this->path);

        if ($candidate === '' || !str_starts_with($candidate, '/')) {
            return false;
        }

        foreach ($this->allowedDirs as $dir) {
            $realDir = realpath($dir) ?: self::normalize($dir);

            if ($realDir !== '' && str_starts_with($candidate, rtrim($realDir, '/').'/')) {
                return true;
            }
        }

        return false;
    }

    private static function normalize(string $path): string
    {
        $parts = [];

        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                array_pop($parts);

                continue;
            }

            $parts[] = $part;
        }

        return str_starts_with($path, '/') ? '/'.implode('/', $parts) : '';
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
