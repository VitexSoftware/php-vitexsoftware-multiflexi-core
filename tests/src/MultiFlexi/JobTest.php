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

use MultiFlexi\Job;

/**
 * Tests for MultiFlexi\Job.
 */
class JobTest extends \PHPUnit\Framework\TestCase
{
    protected Job $object;
    protected \MultiFlexi\ConfigFields $env;

    /**
     * Sets up the fixture.
     */
    protected function setUp(): void
    {
        $this->object = new \MultiFlexi\Job();
        $this->env = new \MultiFlexi\ConfigFields();
        // Mock Application, Company, RunTemplate, executor for Job
        $mockApp = $this->createMock(\MultiFlexi\Application::class);
        $mockApp->method('getDataValue')->willReturn('dummy');
        $mockApp->method('getRecordName')->willReturn('dummy');
        $mockApp->method('getMyKey')->willReturn(1);
        $mockCompany = $this->createMock(\MultiFlexi\Company::class);
        $mockCompany->method('getDataValue')->willReturn('dummy');
        $mockCompany->method('getMyKey')->willReturn(1);
        $mockRunTemplate = $this->createMock(\MultiFlexi\RunTemplate::class);
        $mockRunTemplate->method('getMyKey')->willReturn(1);
        $mockRunTemplate->method('getApplication')->willReturn($mockApp);
        $mockRunTemplate->method('getCompany')->willReturn($mockCompany);
        $mockRunTemplate->method('getDataValue')->willReturn('dummy');
        $mockRunTemplate->method('getRecordName')->willReturn('dummy');
        $this->object->setApplication($mockApp);
        $this->object->setCompany($mockCompany);
        $this->object->setRunTemplate($mockRunTemplate);
        $mockExecutor = $this->getMockBuilder(\MultiFlexi\Executor\Native::class)
            ->setConstructorArgs([$this->object])
            ->onlyMethods(['commandline', 'getPid', 'getExitCode', 'getOutput', 'getErrorOutput', 'setJob', 'launchJob'])
            ->getMock();
        $mockExecutor->method('commandline')->willReturn('dummy');
        $mockExecutor->method('getPid')->willReturn(1);
        $mockExecutor->method('getExitCode')->willReturn(0);
        $mockExecutor->method('getOutput')->willReturn('output');
        $mockExecutor->method('getErrorOutput')->willReturn('error');
        // setJob and launchJob are void methods, do not set willReturn for them
        $this->object->executor = $mockExecutor;
    }

    /**
     * @covers \MultiFlexi\Job::newJob
     */
    public function testnewJob(): void
    {
        // newJob uses Ease\Shared::user(), which is now mocked in setUp
        $result = $this->object->newJob(new \MultiFlexi\RunTemplate(), $this->env, new \DateTime());
        $this->assertIsInt($result);
        $this->assertGreaterThanOrEqual(0, $result);
    }

    /**
     * @covers \MultiFlexi\Job::runBegin
     */
    public function testrunBegin(): void
    {
        $this->object->setMyKey(1);
        // runBegin returns int Job ID
        $result = $this->object->runBegin();
        $this->assertIsInt($result);
    }

    /**
     * @covers \MultiFlexi\Job::runEnd
     */
    public function testrunEnd(): void
    {
        $this->object->setMyKey(1);
        // Provide dummy arguments for runEnd: statusCode, stdout, stderr
        $result = $this->object->runEnd(0, 'stdout', 'stderr');
        $this->assertIsInt($result);
    }

    /**
     * @covers \MultiFlexi\Job::isProvisioned
     */
    public function testisProvisioned(): void
    {
        $this->object->setMyKey(1);
        // Provide dummy runtemplateId
        $result = $this->object->isProvisioned(1);
        $this->assertIsBool($result);
    }

    /**
     * @covers \MultiFlexi\Job::columnDefs
     */
    public function testcolumnDefs(): void
    {
        $result = $this->object->columnDefs();
        $this->assertIsString($result);
        $this->assertStringContainsString('columnDefs', $result);
    }

    /**
     * @covers \MultiFlexi\Job::prepareJob
     */
    public function testprepareJob(): void
    {
        // Provide dummy arguments for prepareJob
        $runTemplateId = 1;
        $envOverride = new \MultiFlexi\ConfigFields();
        $scheduled = new \DateTime();
        $result = $this->object->prepareJob($runTemplateId, $envOverride, $scheduled);
        $this->assertIsString($result);
    }

    /**
     * @covers \MultiFlexi\Job::scheduleJobRun
     */
    public function testscheduleJobRun(): void
    {
        // Provide dummy DateTime argument
        $when = new \DateTime();
        $result = $this->object->scheduleJobRun($when);
        $this->assertIsInt($result);
    }

    /**
     * @covers \MultiFlexi\Job::reportToZabbix
     */
    public function testreportToZabbix(): void
    {
        // Provide array as required by reportToZabbix
        $this->object->getReporter()->setDataValue('phase', 'created');

        $result = $this->object->reportToZabbix('ldd', null, true);
        $this->assertIsBool($result);

        $result = $this->object->reportToZabbix('common');
        $this->assertIsBool($result);
    }

    /**
     * A job blocked before it ran (credential unavailable) must not end an
     * event obligation: the Task stays open and is dispatched again later.
     *
     * @covers \MultiFlexi\Job::updateTaskState
     */
    public function testBlockedEventTaskIsKeptOpen(): void
    {
        $task = new \MultiFlexi\Task();
        $rtId = (int) $task->getPdo()->query('SELECT id FROM runtemplate ORDER BY id LIMIT 1')->fetchColumn();

        if ($rtId === 0) {
            $this->markTestSkipped('No RunTemplate in the test database');
        }

        $task->setData([
            'runtemplate_id' => $rtId,
            'window_start' => (new \DateTime())->format('Y-m-d H:i:s'),
            'window_end' => null,
            'deadline' => null,
            'state' => \MultiFlexi\Task::STATE_RUNNING,
            'attempts' => 0,
            'origin' => \MultiFlexi\Task::ORIGIN_EVENT,
            'created_at' => (new \DateTime())->format('Y-m-d H:i:s'),
        ], true);
        $taskId = $task->insertToSQL();

        try {
            $job = new \MultiFlexi\Job();
            $job->setData([
                'task_id' => $taskId,
                'exitcode' => 75,
                'block_reason' => 'Credential unavailable',
            ], true);
            $job->setMyKey(999999);

            $method = new \ReflectionMethod(\MultiFlexi\Job::class, 'updateTaskState');
            $method->setAccessible(true);
            $method->invoke($job, 75);

            $reloaded = new \MultiFlexi\Task($taskId);
            $this->assertSame(\MultiFlexi\Task::STATE_OPEN, $reloaded->getDataValue('state'));
            $this->assertSame(0, (int) $reloaded->getDataValue('attempts'));
            $this->assertNotEmpty($reloaded->getDataValue('next_attempt_at'));
        } finally {
            $task->deleteFromSQL(['id' => $taskId]);
        }
    }

    /**
     * Only an exit code declared with "retry": false is final.
     *
     * @covers \MultiFlexi\Job::isFinalExitCode
     * @covers \MultiFlexi\Job::updateTaskState
     */
    public function testExitCodeDeclaredNotRetryableEndsTheTask(): void
    {
        $task = new \MultiFlexi\Task();
        $pdo = $task->getPdo();
        $rt = $pdo->query('SELECT id, app_id FROM runtemplate ORDER BY id LIMIT 1')->fetch(\PDO::FETCH_ASSOC);

        if (!$rt) {
            $this->markTestSkipped('No RunTemplate in the test database');
        }

        $appId = (int) $rt['app_id'];
        $insert = $pdo->prepare('INSERT INTO app_exit_codes (app_id, exit_code, lang, description, retry) VALUES (?, ?, ?, ?, ?)');
        $insert->execute([$appId, 97, 'en', 'final', 0]);
        $insert->execute([$appId, 98, 'en', 'transient', 1]);
        $taskIds = [];

        try {
            $job = new \MultiFlexi\Job();
            $job->setData(['runtemplate_id' => $rt['id']], true);
            $job->setMyKey(999999);

            $isFinal = new \ReflectionMethod(\MultiFlexi\Job::class, 'isFinalExitCode');
            $isFinal->setAccessible(true);
            $this->assertTrue($isFinal->invoke($job, 97));
            $this->assertFalse($isFinal->invoke($job, 98));
            $this->assertFalse($isFinal->invoke($job, 99));

            $update = new \ReflectionMethod(\MultiFlexi\Job::class, 'updateTaskState');
            $update->setAccessible(true);

            foreach ([
                \MultiFlexi\Task::ORIGIN_EVENT => \MultiFlexi\Task::STATE_DEAD,
                'schedule' => \MultiFlexi\Task::STATE_FAILED,
            ] as $origin => $expected) {
                $pending = new \MultiFlexi\Task();
                $pending->setData([
                    'runtemplate_id' => $rt['id'],
                    'window_start' => (new \DateTime())->format('Y-m-d H:i:s'),
                    'window_end' => null,
                    'deadline' => null,
                    'state' => \MultiFlexi\Task::STATE_RUNNING,
                    'attempts' => 0,
                    'origin' => $origin,
                    'created_at' => (new \DateTime())->format('Y-m-d H:i:s'),
                ], true);
                $taskIds[] = $taskId = $pending->insertToSQL();

                $job->setDataValue('task_id', $taskId);
                $update->invoke($job, 97);

                $this->assertSame($expected, (new \MultiFlexi\Task($taskId))->getDataValue('state'));
            }
        } finally {
            foreach ($taskIds as $taskId) {
                $task->deleteFromSQL(['id' => $taskId]);
            }

            $pdo->exec('DELETE FROM app_exit_codes WHERE app_id = '.$appId.' AND exit_code IN (97, 98)');
        }
    }

    /**
     * @covers \MultiFlexi\Job::performJob
     */
    public function testperformJob(): void
    {
        // performJob returns void, just call it to ensure no exception
        $this->object->setMyKey(1);
        $this->object->performJob();
        $this->assertTrue(true);
    }

    /**
     * @covers \MultiFlexi\Job::addOutput
     */
    public function testaddOutput(): void
    {
        // Method addOutput does not exist, skip this test
        $this->markTestSkipped('addOutput() does not exist in Job');
    }

    /**
     * @covers \MultiFlexi\Job::getOutputCachePlaintext
     */
    public function testgetOutputCachePlaintext(): void
    {
        // Method getOutputCachePlaintext does not exist, skip this test
        $this->markTestSkipped('getOutputCachePlaintext() does not exist in Job');
    }

    /**
     * @covers \MultiFlexi\Job::getCmdline
     */
    public function testgetCmdline(): void
    {
        // getCmdline expects application to be set
        $mockApp = $this->createMock(\MultiFlexi\Application::class);
        $mockApp->expects($this->any())
            ->method('getDataValue')
            ->willReturn('dummy');
        $this->object->application = $mockApp;
        $result = $this->object->getCmdline();
        $this->assertIsString($result);
    }

    /**
     * @covers \MultiFlexi\Job::getCmdParams
     */
    public function testgetCmdParams(): void
    {
        // getCmdParams expects application to be set
        $mockApp = $this->createMock(\MultiFlexi\Application::class);
        $mockApp->expects($this->any())
            ->method('getDataValue')
            ->willReturn('dummy');
        $this->object->application = $mockApp;
        $result = $this->object->getCmdParams();
        $this->assertIsString($result);
    }

    /**
     * @covers \MultiFlexi\Job::getOutput
     */
    public function testgetOutput(): void
    {
        // getOutput expects data to be set
        $this->object->setDataValue('stdout', 'Test Output');
        $result = $this->object->getOutput();
        $this->assertStringContainsString('Test Output', $result);
    }

    /**
     * @covers \MultiFlexi\Job::cleanUp
     */
    public function testcleanUp(): void
    {
        // cleanUp returns void, just call it
        $this->object->cleanUp();
        $this->assertTrue(true);
    }

    /**
     * @covers \MultiFlexi\Job::launcherScript
     */
    public function testlauncherScript(): void
    {
        $this->object->setMyKey(1);
        $result = $this->object->launcherScript();
        $this->assertIsString($result);
    }

    /**
     * @covers \MultiFlexi\Job::compileEnv
     */
    public function testcompileEnv(): void
    {
        // Skip this test if Environmentor::flatEnv does not exist
        if (!method_exists(\MultiFlexi\Environmentor::class, 'flatEnv')) {
            $this->markTestSkipped('Environmentor::flatEnv() does not exist');
        } else {
            $result = $this->object->compileEnv();
            $this->assertIsArray($result);
        }
    }

    public function testInitialization(): void
    {
        $job = new Job();
        $this->assertInstanceOf(Job::class, $job);
    }

    public function testSomeFunctionality(): void
    {
        $job = new Job();
        $this->assertInstanceOf(Job::class, $job);
        $this->assertArrayHasKey('y', Job::$intervalCode, 'intervalCode should have key y for yearly');
        $this->assertArrayHasKey('n', Job::$intervalSecond, 'intervalSecond should have key n for disabled');
    }

    /**
     * @covers \MultiFlexi\Job::environment
     */
    public function testEnvironment(): void
    {
        $job = new Job();

        // Test getter - should return ConfigFields instance
        $env = $job->environment();
        $this->assertInstanceOf(\MultiFlexi\ConfigFields::class, $env);

        // Test setter - add fields and verify they are added
        $additionalFields = new \MultiFlexi\ConfigFields('Test Fields');
        $testField = new \MultiFlexi\ConfigField('test_key', 'string', 'Test Key', 'Test Description', 'Test Hint', 'test_value');
        $additionalFields->addField($testField);

        $result = $job->environment($additionalFields);
        $this->assertInstanceOf(\MultiFlexi\ConfigFields::class, $result);

        // Verify the fields were added to the environment
        $allFields = $job->environment()->getFields();
        $this->assertIsArray($allFields);
        $this->assertArrayHasKey('test_key', $allFields);
    }

    /**
     * @covers \MultiFlexi\Job::errorKind
     */
    public function testErrorKindLeaksNothingElse(): void
    {
        $this->assertSame('Fatal error AbraFlexi\Exception', \MultiFlexi\Job::errorKind('PHP Fatal error:  Uncaught AbraFlexi\Exception: https://user:secret@host/ password=abc'));
        $this->assertSame('Fatal error memory limit', \MultiFlexi\Job::errorKind('PHP Fatal error:  Allowed memory size of 1 bytes exhausted'));
        $this->assertSame('', \MultiFlexi\Job::errorKind('token=abcdef https://u:p@h/'));
    }
}
