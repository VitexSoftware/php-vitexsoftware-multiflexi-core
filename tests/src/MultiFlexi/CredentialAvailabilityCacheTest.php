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

namespace Test\MultiFlexi;

use MultiFlexi\checkableCredentialInterface;
use MultiFlexi\Credential;
use MultiFlexi\CredentialAvailabilityCache;
use MultiFlexi\CredentialCheckResult;
use MultiFlexi\CredentialState;
use MultiFlexi\CredentialType;
use MultiFlexi\credentialTypeInterface;
use PHPUnit\Framework\TestCase;

/**
 * Both interfaces a credential prototype with a live check implements.
 */
interface CheckableCredentialPrototype extends credentialTypeInterface, checkableCredentialInterface
{
}

/**
 * In-memory credential_check table.
 */
class InMemoryCredentialAvailability extends CredentialAvailabilityCache
{
    /**
     * @var array<int, array<string, mixed>>
     */
    public array $rows = [];

    public function __construct()
    {
    }

    #[\Override]
    public function store(int $credentialId, CredentialCheckResult $result, string $source = self::SOURCE_PROBE): bool
    {
        $this->rows[$credentialId] = [
            'id' => $credentialId,
            'credentials_id' => $credentialId,
            'state' => $result->state->value,
            'message' => $result->message,
            'details' => json_encode($result->details),
            'checked_at' => $result->checkedAt,
            'ttl' => $result->ttl,
            'source' => $source,
        ];

        return true;
    }

    #[\Override]
    protected function row(int $credentialId, bool $rethrow = false): ?array
    {
        return $this->rows[$credentialId] ?? null;
    }
}

/**
 * Probes must be rate limited by the shared cache (Redmine spoje#20887).
 */
class CredentialAvailabilityCacheTest extends TestCase
{
    private int $probes = 0;

    public function testFreshResultIsServedWithoutProbe(): void
    {
        $cache = new InMemoryCredentialAvailability();
        $credential = $this->credential(new CredentialCheckResult(CredentialState::Available, 'ok', time(), 300));

        $this->assertSame(CredentialState::Available, $cache->check($credential)->state);
        $this->assertSame(CredentialState::Available, $cache->check($credential)->state);
        $this->assertSame(CredentialState::Available, $cache->check($credential)->state);
        $this->assertSame(1, $this->probes);
        $this->assertSame('probe', $cache->rows[7]['source']);
    }

    public function testExpiredResultTriggersNewProbe(): void
    {
        $cache = new InMemoryCredentialAvailability();
        $credential = $this->credential(new CredentialCheckResult(CredentialState::Available, 'ok', time() - 400, 300));

        $cache->check($credential);
        $cache->check($credential);
        $this->assertSame(2, $this->probes);
    }

    public function testForceIgnoresCache(): void
    {
        $cache = new InMemoryCredentialAvailability();
        $credential = $this->credential(new CredentialCheckResult(CredentialState::Available, 'ok', time(), 300));

        $cache->check($credential);
        $cache->check($credential, true);
        $this->assertSame(2, $this->probes);
    }

    public function testJobSuccessOverridesUnavailableAndSkipsProbe(): void
    {
        $cache = new InMemoryCredentialAvailability();
        $cache->store(7, new CredentialCheckResult(CredentialState::Unavailable, 'down', time() - 10, 60));
        $cache->recordSuccess(7);
        $credential = $this->credential(new CredentialCheckResult(CredentialState::Unavailable, 'down', time(), 60));

        $result = $cache->check($credential);

        $this->assertSame(CredentialState::Available, $result->state);
        $this->assertSame('job', $cache->rows[7]['source']);
        $this->assertSame(0, $this->probes);
    }

    public function testUnknownResultIsNotStored(): void
    {
        $cache = new InMemoryCredentialAvailability();
        $credential = $this->credential(new CredentialCheckResult(CredentialState::Unknown, '', time(), 0));

        $cache->check($credential);
        $this->assertSame([], $cache->rows);
    }

    public function testJobSuccessKeepsProbeDetails(): void
    {
        $cache = new InMemoryCredentialAvailability();
        $cache->store(7, new CredentialCheckResult(CredentialState::Available, '', time() - 1000, 300, ['cert_valid_to' => '1893456000']));

        $cache->recordSuccess(7);

        $last = $cache->last(7);
        $this->assertNotNull($last);
        $this->assertSame(CredentialState::Available, $last->state);
        $this->assertSame(['cert_valid_to' => '1893456000'], $last->details);
        $this->assertSame(CredentialAvailabilityCache::SOURCE_JOB, $cache->lastSource(7));
    }

    public function testLastIgnoresTtl(): void
    {
        $cache = new InMemoryCredentialAvailability();
        $cache->store(7, new CredentialCheckResult(CredentialState::Misconfigured, 'Certificate is blocked', time() - 10000, 300));

        $this->assertNull($cache->cached(7));
        $this->assertSame('Certificate is blocked', $cache->last(7)?->message);
        $this->assertNull($cache->last(8));
    }

    public function testFromRowRoundTrip(): void
    {
        $result = CredentialAvailabilityCache::fromRow([
            'state' => 'misconfigured',
            'message' => 'bad dsn',
            'details' => '{"host":"x","port":25}',
            'checked_at' => 100,
            'ttl' => 300,
        ]);

        $this->assertSame(CredentialState::Misconfigured, $result->state);
        $this->assertSame(['host' => 'x', 'port' => '25'], $result->details);
        $this->assertSame(400, $result->checkedAt + $result->ttl);
    }

    private function credential(CredentialCheckResult $probeResult): Credential
    {
        $prototype = $this->createStub(CheckableCredentialPrototype::class);
        $prototype->method('checkAvailability')->willReturnCallback(function () use ($probeResult): CredentialCheckResult {
            ++$this->probes;

            return $probeResult;
        });

        $type = $this->createStub(CredentialType::class);
        $type->method('getPrototype')->willReturn($prototype);

        $credential = $this->createStub(Credential::class);
        $credential->method('getMyKey')->willReturn(7);
        $credential->method('getCredentialType')->willReturn($type);

        return $credential;
    }
}
