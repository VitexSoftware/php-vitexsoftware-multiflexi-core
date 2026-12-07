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

namespace MultiFlexi;

/**
 * Shared, TTL-bound cache of credential availability results.
 *
 * A prototype's checkAvailability() may talk to a remote service. Calling it
 * on every job start and every page render turns a health check into a
 * steady stream of requests to somebody else's server; with Mail credentials
 * pointed at Microsoft 365 that got our whole IP range blocked (Redmine
 * spoje#20887). All callers (executor gate, web UI) go through this class,
 * which keeps the last result per credential in table credential_check and
 * re-runs the live check only after the result's ttl has expired.
 *
 * Two kinds of rows:
 *  - source=probe: the result of the prototype's own check;
 *  - source=job:   a job that uses the credential finished successfully,
 *                  which proves availability without any extra traffic
 *                  (see recordSuccess()). Failures are not recorded that way,
 *                  because a non-zero exit code does not tell which of the
 *                  job's credentials (if any) was at fault.
 *
 * When the table does not exist yet (database not migrated) every call falls
 * back to the live check, exactly as before.
 *
 * Not named CredentialAvailability: multiflexi-zabbix ships its own
 * MultiFlexi\CredentialAvailability helper class.
 *
 * @no-named-arguments
 */
class CredentialAvailabilityCache extends Engine
{
    public const SOURCE_PROBE = 'probe';
    public const SOURCE_JOB = 'job';

    /**
     * How long a successful job vouches for its credentials, in seconds.
     */
    public const JOB_SUCCESS_TTL = 900;

    public function __construct()
    {
        $this->myTable = 'credential_check';
        parent::__construct(null, ['autoload' => false]);
    }

    /**
     * Availability of a credential: cached result while fresh, live check otherwise.
     *
     * @param Credential $credential loaded credential
     * @param bool       $force      ignore the cached result and run the live check
     */
    public function check(Credential $credential, bool $force = false): CredentialCheckResult
    {
        $credentialId = (int) $credential->getMyKey();
        $prototype = $credential->getCredentialType()?->getPrototype();

        if ($credentialId === 0 || !$prototype instanceof checkableCredentialInterface) {
            return new CredentialCheckResult(CredentialState::Unknown, _('Availability check not implemented for this credential type'), time(), 0);
        }

        if ($force === false) {
            $cached = $this->cached($credentialId);

            if ($cached !== null) {
                return $cached;
            }
        }

        $result = $prototype->checkAvailability();

        if ($result->state !== CredentialState::Unknown && $result->ttl > 0) {
            $this->store($credentialId, $result, self::SOURCE_PROBE);
        }

        return $result;
    }

    /**
     * Stored result for the credential if it is still within its ttl.
     */
    public function cached(int $credentialId, ?int $now = null): ?CredentialCheckResult
    {
        $row = $this->row($credentialId);

        if ($row === null) {
            return null;
        }

        $result = self::fromRow($row);

        return $result->checkedAt + $result->ttl > ($now ?? time()) ? $result : null;
    }

    /**
     * Passive health signal: a job using this credential exited 0.
     */
    public function recordSuccess(int $credentialId, int $ttl = self::JOB_SUCCESS_TTL): void
    {
        if ($credentialId <= 0) {
            return;
        }

        // Keep what the last probe learned (e.g. certificate metadata in
        // details): a successful job vouches for availability, it does not
        // know anything about the credential itself.
        $previous = $this->last($credentialId);

        $this->store(
            $credentialId,
            new CredentialCheckResult(CredentialState::Available, _('A job using this credential finished successfully'), time(), $ttl, $previous?->details ?? []),
            self::SOURCE_JOB,
        );
    }

    /**
     * Last stored result regardless of its ttl (null when never checked).
     *
     * For display only - the web UI shows it together with checkedAt instead of
     * running a probe itself (the probe may need secrets www-data cannot read).
     * Gates must use cached() / check().
     */
    public function last(int $credentialId): ?CredentialCheckResult
    {
        $row = $this->row($credentialId);

        return $row === null ? null : self::fromRow($row);
    }

    /**
     * Source (probe|job) of the last stored result, null when never checked.
     */
    public function lastSource(int $credentialId): ?string
    {
        $row = $this->row($credentialId);

        return $row === null ? null : (string) ($row['source'] ?? '');
    }

    /**
     * Expire the stored result so the next privileged caller (housekeeper
     * cycle, executor gate) runs the live check again. State, message and
     * details stay for display meanwhile.
     */
    public function invalidate(int $credentialId): bool
    {
        try {
            $this->getFluentPDO(false, true)->update($this->getMyTable())->set(['ttl' => 0])->where('credentials_id', $credentialId)->execute();

            return true;
        } catch (\Throwable $exc) {
            $this->addStatusMessage(sprintf(_('Cannot invalidate credential availability: %s'), $exc->getMessage()), 'debug');

            return false;
        }
    }

    /**
     * Insert or replace the stored result of one credential.
     */
    public function store(int $credentialId, CredentialCheckResult $result, string $source = self::SOURCE_PROBE): bool
    {
        $data = [
            'credentials_id' => $credentialId,
            'state' => $result->state->value,
            'message' => $result->message,
            'details' => json_encode($result->details, \JSON_UNESCAPED_UNICODE) ?: '{}',
            'checked_at' => $result->checkedAt ?: time(),
            'ttl' => $result->ttl,
            'source' => $source,
        ];

        try {
            $existing = $this->row($credentialId, true);

            if ($existing !== null) {
                $this->getFluentPDO(false, true)->update($this->getMyTable())->set($data)->where('id', $existing['id'])->execute();
            } else {
                $this->getFluentPDO(false, true)->insertInto($this->getMyTable(), $data)->execute();
            }

            return true;
        } catch (\Throwable $exc) {
            $this->addStatusMessage(sprintf(_('Cannot store credential availability: %s'), $exc->getMessage()), 'debug');

            return false;
        }
    }

    /**
     * @param array<string, mixed> $row credential_check row
     */
    public static function fromRow(array $row): CredentialCheckResult
    {
        $details = json_decode((string) ($row['details'] ?? ''), true);

        return new CredentialCheckResult(
            CredentialState::tryFrom((string) $row['state']) ?? CredentialState::Unknown,
            (string) ($row['message'] ?? ''),
            (int) $row['checked_at'],
            (int) $row['ttl'],
            \is_array($details) ? array_map(static fn ($value): string => \is_scalar($value) ? (string) $value : (string) json_encode($value), $details) : [],
        );
    }

    /**
     * @return null|array<string, mixed>
     */
    protected function row(int $credentialId, bool $rethrow = false): ?array
    {
        try {
            $row = $this->listingQuery()->where('credentials_id', $credentialId)->fetch();
        } catch (\Throwable $exc) {
            if ($rethrow) {
                throw $exc;
            }

            // Table missing (database not migrated yet) or not reachable: no cache.
            return null;
        }

        return \is_array($row) ? $row : null;
    }
}
