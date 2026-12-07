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
 * Public metadata of an X.509 client certificate - never the private key or password.
 *
 * Privileged code (credential prototype check running as the multiflexi user)
 * builds it from the secret and stores toDetails() in credential_check.details;
 * the web UI rebuilds it with fromDetails() and renders it without ever touching
 * the certificate itself. Any credential prototype using a client certificate
 * can reuse the same detail keys and therefore the same UI panel.
 *
 * @no-named-arguments
 */
final class CertificateInfo
{
    public const DETAIL_PREFIX = 'cert_';

    /**
     * Subject / issuer attributes kept in details: attribute => detail key suffix.
     */
    private const NAME_ATTRIBUTES = [
        'CN' => 'cn',
        'O' => 'o',
        'organizationIdentifier' => 'org_id',
        'L' => 'l',
        'C' => 'c',
    ];

    /**
     * @param array<string, string> $subject subject attributes (CN, O, organizationIdentifier, ...)
     * @param array<string, string> $issuer  issuer attributes (CN, O, L, C, ...)
     */
    public function __construct(
        public readonly array $subject,
        public readonly array $issuer,
        public readonly string $serialHex,
        public readonly string $serialDec,
        public readonly int $validFrom,
        public readonly int $validTo,
        public readonly string $signatureAlgorithm = '',
        public readonly int $version = 0,
    ) {
    }

    /**
     * Metadata of a PEM certificate or of the certificate inside a PKCS#12 bundle.
     *
     * @throws CertificateException
     */
    public static function fromBlob(string $blob, string $password = ''): self
    {
        return str_contains($blob, '-----BEGIN CERTIFICATE-----')
            ? self::fromX509($blob)
            : self::fromPkcs12($blob, $password);
    }

    /**
     * @throws CertificateException
     */
    public static function fromPkcs12(string $blob, string $password): self
    {
        $certs = [];

        while (openssl_error_string() !== false) {
            // drain stale OpenSSL errors so the diagnosis below is about this call
        }

        if (!openssl_pkcs12_read($blob, $certs, $password)) {
            $opensslError = '';

            while (($msg = openssl_error_string()) !== false) {
                $opensslError .= $msg.' ';
            }

            if (str_contains($opensslError, 'mac verify failure') || str_contains($opensslError, 'invalid password')) {
                throw new CertificateException(_('Cannot open certificate: wrong password'), CertificateException::WRONG_PASSWORD);
            }

            // The OpenSSL text travels as the previous exception for privileged
            // logs only; the message itself is stored and displayed.
            throw new CertificateException(_('Cannot read PKCS#12 certificate'), CertificateException::UNPARSEABLE, new \RuntimeException(trim($opensslError)));
        }

        if (empty($certs['cert'])) {
            throw new CertificateException(_('No certificate found in PKCS#12 file'), CertificateException::NO_CERTIFICATE);
        }

        return self::fromX509($certs['cert']);
    }

    /**
     * @param \OpenSSLCertificate|string $certificate PEM string or certificate resource
     *
     * @throws CertificateException
     */
    public static function fromX509($certificate): self
    {
        $x509 = openssl_x509_parse($certificate);

        if (!\is_array($x509) || !isset($x509['validFrom_time_t'], $x509['validTo_time_t'])) {
            throw new CertificateException(_('Cannot parse X.509 certificate'), CertificateException::UNPARSEABLE);
        }

        $serialHex = (string) ($x509['serialNumberHex'] ?? '');
        $serialDec = (string) ($x509['serialNumber'] ?? '');

        if (str_starts_with($serialDec, '0x') || $serialDec === '') {
            $serialDec = self::hexToDec($serialHex);
        }

        return new self(
            self::flattenName(\is_array($x509['subject'] ?? null) ? $x509['subject'] : []),
            self::flattenName(\is_array($x509['issuer'] ?? null) ? $x509['issuer'] : []),
            $serialHex,
            $serialDec,
            (int) $x509['validFrom_time_t'],
            (int) $x509['validTo_time_t'],
            (string) ($x509['signatureTypeLN'] ?? ''),
            isset($x509['version']) ? (int) $x509['version'] + 1 : 0,
        );
    }

    /**
     * Rebuild from credential_check details; null when the details hold no certificate.
     *
     * @param array<string, mixed> $details
     */
    public static function fromDetails(array $details): ?self
    {
        $p = self::DETAIL_PREFIX;

        if (!isset($details[$p.'valid_to'], $details[$p.'valid_from'])) {
            return null;
        }

        $subject = [];
        $issuer = [];

        foreach (self::NAME_ATTRIBUTES as $attribute => $suffix) {
            if (isset($details[$p.'subject_'.$suffix]) && $details[$p.'subject_'.$suffix] !== '') {
                $subject[$attribute] = (string) $details[$p.'subject_'.$suffix];
            }

            if (isset($details[$p.'issuer_'.$suffix]) && $details[$p.'issuer_'.$suffix] !== '') {
                $issuer[$attribute] = (string) $details[$p.'issuer_'.$suffix];
            }
        }

        return new self(
            $subject,
            $issuer,
            (string) ($details[$p.'serial_hex'] ?? ''),
            (string) ($details[$p.'serial_dec'] ?? ''),
            (int) $details[$p.'valid_from'],
            (int) $details[$p.'valid_to'],
            (string) ($details[$p.'signature_algorithm'] ?? ''),
            (int) ($details[$p.'version'] ?? 0),
        );
    }

    /**
     * Flat, string-only representation for credential_check.details.
     *
     * @return array<string, string>
     */
    public function toDetails(): array
    {
        $p = self::DETAIL_PREFIX;
        $details = [];

        foreach (self::NAME_ATTRIBUTES as $attribute => $suffix) {
            if (isset($this->subject[$attribute])) {
                $details[$p.'subject_'.$suffix] = $this->subject[$attribute];
            }

            if (isset($this->issuer[$attribute])) {
                $details[$p.'issuer_'.$suffix] = $this->issuer[$attribute];
            }
        }

        $details[$p.'serial_hex'] = $this->serialHex;
        $details[$p.'serial_dec'] = $this->serialDec;
        $details[$p.'valid_from'] = (string) $this->validFrom;
        $details[$p.'valid_to'] = (string) $this->validTo;
        $details[$p.'signature_algorithm'] = $this->signatureAlgorithm;
        $details[$p.'version'] = (string) $this->version;

        return $details;
    }

    /**
     * Whether a details key belongs to certificate metadata (UI renders those separately).
     */
    public static function isDetailKey(string $key): bool
    {
        return str_starts_with($key, self::DETAIL_PREFIX);
    }

    public function isExpired(?int $now = null): bool
    {
        return ($now ?? time()) > $this->validTo;
    }

    public function isNotYetValid(?int $now = null): bool
    {
        return ($now ?? time()) < $this->validFrom;
    }

    /**
     * Whole days until expiry (negative once expired).
     */
    public function daysRemaining(?int $now = null): int
    {
        return (int) floor(($this->validTo - ($now ?? time())) / 86400);
    }

    /**
     * Remaining share of the validity period, 0-100.
     */
    public function remainingPercent(?int $now = null): int
    {
        $total = $this->validTo - $this->validFrom;

        if ($total <= 0) {
            return 0;
        }

        return (int) max(0, min(100, round((($this->validTo - ($now ?? time())) / $total) * 100)));
    }

    /**
     * @param array<int|string, mixed> $name openssl_x509_parse() subject/issuer
     *
     * @return array<string, string>
     */
    private static function flattenName(array $name): array
    {
        $flat = [];

        foreach ($name as $attribute => $value) {
            $flat[(string) $attribute] = \is_array($value) ? implode(', ', array_map('strval', $value)) : (string) $value;
        }

        return $flat;
    }

    private static function hexToDec(string $hex): string
    {
        $hex = ltrim(strtolower($hex), '0x');

        if ($hex === '') {
            return '0';
        }

        if (\function_exists('gmp_init')) {
            return gmp_strval(gmp_init($hex, 16), 10);
        }

        if (\function_exists('bcadd')) {
            $dec = '0';

            foreach (str_split($hex) as $digit) {
                $dec = bcadd(bcmul($dec, '16'), (string) hexdec($digit));
            }

            return $dec;
        }

        return (string) hexdec($hex);
    }
}
