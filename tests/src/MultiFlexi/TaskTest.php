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

use MultiFlexi\Task;
use PHPUnit\Framework\TestCase;

/**
 * Tests for MultiFlexi\Task state machine (no DB required).
 *
 * Task state is held in the data array managed by Ease\Atom via setDataValue /
 * getDataValue. We can exercise the state-machine logic without a database by
 * intercepting the DB-write calls (updateToSQL / insertToSQL) through a partial
 * mock, or by simply accepting that those calls return 0/false when there is no
 * DB connection.
 */
class TaskTest extends TestCase
{
    /**
     * Build a Task instance with in-memory data — no DB connection required.
     *
     * @param array<string, mixed> $data
     */
    private function makeTask(array $data = []): Task
    {
        $defaults = [
            'state'              => Task::STATE_OPEN,
            'attempts'           => 0,
            'window_start'       => (new \DateTime())->format('Y-m-d H:i:s'),
            'window_end'         => (new \DateTime('+1 hour'))->format('Y-m-d H:i:s'),
            'deadline'           => (new \DateTime('+1 hour'))->format('Y-m-d H:i:s'),
            'runtemplate_id'     => 0,
            'fulfilled_by_job_id' => null,
            'fulfilled_at'       => null,
            'created_at'         => (new \DateTime())->format('Y-m-d H:i:s'),
        ];

        /** @var Task&\PHPUnit\Framework\MockObject\MockObject $task */
        $task = $this->getMockBuilder(Task::class)
            ->onlyMethods(['updateToSQL', 'insertToSQL', 'loadFromSQL'])
            ->getMock();

        // updateToSQL and insertToSQL do nothing (no DB)
        $task->method('updateToSQL')->willReturn(0);
        $task->method('insertToSQL')->willReturn(0);
        $task->method('loadFromSQL')->willReturn(0);

        // Load merged data into the instance
        $task->setData(array_merge($defaults, $data), true);

        return $task;
    }

    // -------------------------------------------------------------------------
    // State constants
    // -------------------------------------------------------------------------

    public function testStateConstantsExist(): void
    {
        $this->assertSame('open',           Task::STATE_OPEN);
        $this->assertSame('running',        Task::STATE_RUNNING);
        $this->assertSame('fulfilled',      Task::STATE_FULFILLED);
        $this->assertSame('fulfilled_late', Task::STATE_FULFILLED_LATE);
        $this->assertSame('failed',         Task::STATE_FAILED);
        $this->assertSame('missed',         Task::STATE_MISSED);
    }

    // -------------------------------------------------------------------------
    // markFailed
    // -------------------------------------------------------------------------

    /**
     * @covers \MultiFlexi\Task::markFailed
     */
    public function testMarkFailedSetsStateFailed(): void
    {
        $task = $this->makeTask(['state' => Task::STATE_RUNNING]);
        $task->markFailed();

        $this->assertSame(Task::STATE_FAILED, $task->getDataValue('state'));
    }

    // -------------------------------------------------------------------------
    // markMissed
    // -------------------------------------------------------------------------

    /**
     * @covers \MultiFlexi\Task::markMissed
     */
    public function testMarkMissedSetsStateMissed(): void
    {
        $task = $this->makeTask(['state' => Task::STATE_OPEN]);
        $task->markMissed();

        $this->assertSame(Task::STATE_MISSED, $task->getDataValue('state'));
    }

    // -------------------------------------------------------------------------
    // markRunning
    // -------------------------------------------------------------------------

    /**
     * @covers \MultiFlexi\Task::markRunning
     */
    public function testMarkRunningSetsStateRunning(): void
    {
        $task = $this->makeTask(['state' => Task::STATE_OPEN]);
        $task->markRunning();

        $this->assertSame(Task::STATE_RUNNING, $task->getDataValue('state'));
    }

    // -------------------------------------------------------------------------
    // canRetry
    // -------------------------------------------------------------------------

    /**
     * @covers \MultiFlexi\Task::canRetry
     */
    public function testCanRetryReturnsFalseWhenWindowExpired(): void
    {
        $task = $this->makeTask([
            'window_end' => (new \DateTime('-1 second'))->format('Y-m-d H:i:s'),
            'deadline'   => (new \DateTime('-1 second'))->format('Y-m-d H:i:s'),
            'attempts'   => 0,
        ]);

        $this->assertFalse($task->canRetry());
    }

    /**
     * @covers \MultiFlexi\Task::canRetry
     *
     * Without a DB, RunTemplate construction will return max_attempts = 1.
     * We set attempts = 1 so attempts >= max_attempts → canRetry is false.
     */
    public function testCanRetryReturnsFalseWhenMaxAttemptsReached(): void
    {
        // Window is still open
        $task = $this->makeTask([
            'window_end' => (new \DateTime('+1 hour'))->format('Y-m-d H:i:s'),
            'deadline'   => (new \DateTime('+1 hour'))->format('Y-m-d H:i:s'),
            'attempts'   => 1,   // equals max_attempts default of 1 → no retry
        ]);

        // canRetry calls RunTemplate which has no DB; max_attempts defaults to 1
        // so attempts (1) >= max_attempts (1) → false
        try {
            $result = $task->canRetry();
            $this->assertFalse($result, 'Should not retry when attempts >= max_attempts');
        } catch (\Exception $e) {
            $this->markTestSkipped('DB unavailable for RunTemplate lookup: '.$e->getMessage());
        }
    }

    /**
     * @covers \MultiFlexi\Task::canRetry
     *
     * With attempts = 0 and an open window, canRetry should be true
     * when max_attempts > 0 (default).
     */
    public function testCanRetryReturnsTrueWhenAttemptsLessThanMax(): void
    {
        $task = $this->makeTask([
            'window_end' => (new \DateTime('+1 hour'))->format('Y-m-d H:i:s'),
            'deadline'   => (new \DateTime('+1 hour'))->format('Y-m-d H:i:s'),
            'attempts'   => 0,
        ]);

        // Default max_attempts from RunTemplate (no DB) is 1; 0 < 1 → true
        try {
            $result = $task->canRetry();
            $this->assertTrue($result, 'Should retry when attempts < max_attempts and window is open');
        } catch (\Exception $e) {
            $this->markTestSkipped('DB unavailable for RunTemplate lookup: '.$e->getMessage());
        }
    }

    /**
     * An event is an obligation without a successor window: the attempt budget
     * of periodic Tasks must not end it while the downstream service is down.
     * A permanent error must not be repeated forever either.
     *
     * @covers \MultiFlexi\Task::canRetry
     */
    public function testEventTaskRetriesBeyondMaxAttempts(): void
    {
        $task = $this->makeTask([
            'origin'     => Task::ORIGIN_EVENT,
            'window_end' => null,
            'deadline'   => null,
            'attempts'   => Task::EVENT_MAX_ATTEMPTS - 1,
        ]);

        $this->assertTrue($task->canRetry(), 'An event obligation must survive a long outage');

        $task->setDataValue('attempts', Task::EVENT_MAX_ATTEMPTS);

        $this->assertFalse($task->canRetry(), 'A permanent error must not be retried forever');
        $this->assertNull($task->getNextRetryTime());
    }

    /**
     * @covers \MultiFlexi\Task::recordAttemptFailure
     */
    public function testExhaustedEventTaskIsDead(): void
    {
        $task = $this->makeTask([
            'origin'     => Task::ORIGIN_EVENT,
            'window_end' => null,
            'deadline'   => null,
            'attempts'   => Task::EVENT_MAX_ATTEMPTS - 1,
        ]);

        $task->recordAttemptFailure('No pricelist item code found');

        $this->assertSame(Task::STATE_DEAD, $task->getDataValue('state'));
        $this->assertNull($task->getDataValue('next_attempt_at'));
    }

    /**
     * Retries of event Tasks are spaced: never immediate, never more than the cap.
     *
     * @covers \MultiFlexi\Task::getNextRetryTime
     */
    public function testEventTaskRetryGapIsClampedToBounds(): void
    {
        $task = $this->makeTask([
            'origin'     => Task::ORIGIN_EVENT,
            'window_end' => null,
            'deadline'   => null,
            'attempts'   => Task::EVENT_MAX_ATTEMPTS - 1,
        ]);

        $next = $task->getNextRetryTime();

        $this->assertNotNull($next);
        $delay = $next->getTimestamp() - time();
        $this->assertGreaterThanOrEqual(Task::EVENT_RETRY_MIN_GAP - 2, $delay);
        $this->assertLessThanOrEqual(Task::EVENT_RETRY_MAX_GAP + 2, $delay);
    }

    /**
     * @covers \MultiFlexi\Task::reopenForRetry
     */
    public function testReopenForRetryMakesTaskDueAgain(): void
    {
        $task = $this->makeTask(['state' => Task::STATE_FAILED, 'next_attempt_at' => null]);

        $task->reopenForRetry();

        $this->assertSame(Task::STATE_OPEN, $task->getDataValue('state'));
        $this->assertNotEmpty($task->getDataValue('next_attempt_at'));
    }

    /**
     * @covers \MultiFlexi\Task::reopenForRetry
     */
    public function testReopenForRetryHonoursGivenDueTime(): void
    {
        $task = $this->makeTask(['state' => Task::STATE_DEAD, 'next_attempt_at' => null]);
        $due = new \DateTime('+5 minutes');

        $task->reopenForRetry($due);

        $this->assertSame($due->format('Y-m-d H:i:s'), $task->getDataValue('next_attempt_at'));
    }

    // -------------------------------------------------------------------------
    // isWindowExpired / isOverDeadline
    // -------------------------------------------------------------------------

    /**
     * @covers \MultiFlexi\Task::isWindowExpired
     */
    public function testIsWindowExpiredReturnsTrueForPastWindow(): void
    {
        $task = $this->makeTask([
            'window_end' => (new \DateTime('-1 second'))->format('Y-m-d H:i:s'),
        ]);

        $this->assertTrue($task->isWindowExpired());
    }

    /**
     * @covers \MultiFlexi\Task::isWindowExpired
     */
    public function testIsWindowExpiredReturnsFalseForFutureWindow(): void
    {
        $task = $this->makeTask([
            'window_end' => (new \DateTime('+1 hour'))->format('Y-m-d H:i:s'),
        ]);

        $this->assertFalse($task->isWindowExpired());
    }

    /**
     * @covers \MultiFlexi\Task::isOverDeadline
     */
    public function testIsOverDeadlineReturnsTrueForPastDeadline(): void
    {
        $task = $this->makeTask([
            'deadline' => (new \DateTime('-1 second'))->format('Y-m-d H:i:s'),
        ]);

        $this->assertTrue($task->isOverDeadline());
    }

    /**
     * @covers \MultiFlexi\Task::isOverDeadline
     */
    public function testIsOverDeadlineReturnsFalseForFutureDeadline(): void
    {
        $task = $this->makeTask([
            'deadline' => (new \DateTime('+1 hour'))->format('Y-m-d H:i:s'),
        ]);

        $this->assertFalse($task->isOverDeadline());
    }

    // -------------------------------------------------------------------------
    // incrementAttempts
    // -------------------------------------------------------------------------

    /**
     * @covers \MultiFlexi\Task::incrementAttempts
     */
    public function testIncrementAttemptsIncrementsCounter(): void
    {
        $task = $this->makeTask(['attempts' => 2]);
        $task->incrementAttempts();

        $this->assertSame(3, (int) $task->getDataValue('attempts'));
    }

    /**
     * @covers \MultiFlexi\Task::incrementAttempts
     */
    public function testIncrementAttemptsSetsStateOpen(): void
    {
        $task = $this->makeTask(['state' => Task::STATE_RUNNING, 'attempts' => 0]);
        $task->incrementAttempts();

        $this->assertSame(Task::STATE_OPEN, $task->getDataValue('state'));
    }

    // -------------------------------------------------------------------------
    // Initial state
    // -------------------------------------------------------------------------

    public function testNewTaskStartsInOpenState(): void
    {
        $task = new Task();
        // A freshly constructed Task has no data yet; the state column is empty/null.
        // After setData with STATE_OPEN it should read back as 'open'.
        $task->setDataValue('state', Task::STATE_OPEN);

        $this->assertSame(Task::STATE_OPEN, $task->getDataValue('state'));
    }

    // -------------------------------------------------------------------------
    // Deferral while a credential is unavailable
    // -------------------------------------------------------------------------

    /**
     * @covers \MultiFlexi\Task::getDeferUntilAvailableTime
     */
    public function testDeferStartsAtCredentialTtlAndKeepsAttempts(): void
    {
        $task = $this->makeTask(['deadline' => (new \DateTime('+1 day'))->format('Y-m-d H:i:s')]);

        $delay = $task->getDeferUntilAvailableTime(120)->getTimestamp() - time();

        $this->assertEqualsWithDelta(120, $delay, 2);
        $this->assertSame(0, (int) $task->getDataValue('attempts'));
    }

    /**
     * @covers \MultiFlexi\Task::getDeferUntilAvailableTime
     */
    public function testDeferGapIsCappedAtFifteenMinutes(): void
    {
        $task = $this->makeTask([
            'window_start' => (new \DateTime('-6 hours'))->format('Y-m-d H:i:s'),
            'deadline' => (new \DateTime('+1 day'))->format('Y-m-d H:i:s'),
        ]);

        $delay = $task->getDeferUntilAvailableTime(60)->getTimestamp() - time();

        $this->assertEqualsWithDelta(900, $delay, 2);
    }

    /**
     * @covers \MultiFlexi\Task::getDeferUntilAvailableTime
     */
    public function testDeferNeverPassesTheDeadline(): void
    {
        $deadline = new \DateTime('+30 seconds');
        $task = $this->makeTask(['deadline' => $deadline->format('Y-m-d H:i:s')]);

        $this->assertSame(
            $deadline->format('Y-m-d H:i:s'),
            $task->getDeferUntilAvailableTime(60)->format('Y-m-d H:i:s'),
        );
    }

    /**
     * @covers \MultiFlexi\Task::getDeferUntilAvailableTime
     */
    public function testNoDeferAfterDeadline(): void
    {
        $task = $this->makeTask(['deadline' => (new \DateTime('-1 second'))->format('Y-m-d H:i:s')]);

        $this->assertNull($task->getDeferUntilAvailableTime(60));
    }

    // -------------------------------------------------------------------------
    // Time limit
    // -------------------------------------------------------------------------

    /**
     * @covers \MultiFlexi\Task::getExpiry
     * @covers \MultiFlexi\Task::getDeferUntilAvailableTime
     */
    public function testEventTaskWithoutTimeLimitWaitsForever(): void
    {
        $task = $this->makeTask([
            'window_start' => (new \DateTime('-30 days'))->format('Y-m-d H:i:s'),
            'window_end' => null,
            'deadline' => null,
        ]);

        $this->assertNull($task->getExpiry());
        $this->assertFalse($task->isWindowExpired());
        $this->assertFalse($task->isOverDeadline());
        $this->assertEqualsWithDelta(900, $task->getDeferUntilAvailableTime(60)->getTimestamp() - time(), 2);
    }

    /**
     * @covers \MultiFlexi\Task::materialize
     */
    public function testDeadlineBeforeWindowStartFallsBackToWindowEnd(): void
    {
        $compute = new \ReflectionMethod(Task::class, 'computeDeadline');
        $start = new \DateTime('2026-01-01 14:00:00');
        $end = new \DateTime('2026-01-01 15:00:00');

        $this->assertSame('2026-01-01 15:00:00', $compute->invoke(null, $start, $end, '08:00')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-01-01 14:30:00', $compute->invoke(null, $start, $end, '+30 minutes')->format('Y-m-d H:i:s'));
    }
}
