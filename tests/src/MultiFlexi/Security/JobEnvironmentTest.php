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

namespace Test\MultiFlexi\Security;

use MultiFlexi\Application;
use MultiFlexi\ConfigField;
use MultiFlexi\ConfigFields;
use MultiFlexi\Job;
use MultiFlexi\RunTemplate;
use PHPUnit\Framework\TestCase;

class JobEnvironmentTest extends TestCase
{
    private function job(): Job
    {
        $application = new Application();
        $application->setDataValue('executable', 'tool');
        $application->setDataValue('cmdparams', '--user {LOGIN} --pass {PASS}');
        $runTemplate = $this->createMock(RunTemplate::class);
        $runTemplate->method('credentialsEnvironment')->willReturn(new ConfigFields('c'));

        $job = new Job();

        foreach (['application' => $application, 'runTemplate' => $runTemplate, 'company' => new \MultiFlexi\Company()] as $name => $value) {
            (new \ReflectionProperty(Job::class, $name))->setValue($job, $value);
        }

        $job->setEnvironment((new ConfigFields('env'))
            ->addField(new ConfigField('LOGIN', 'string', 'LOGIN', '', '', 'admin'))
            ->addField(new ConfigField('PASS', 'password', 'PASS', '', '', 's3 cret')));

        return $job;
    }

    public function testCommandlines(): void
    {
        $job = $this->job();

        $this->assertSame('tool --user admin --pass s3\ cret', $job->getCmdline());
        $this->assertSame('tool --user admin --pass ***REDACTED***', $job->getRedactedCmdline());
        $this->assertSame('tool --user admin --pass ***REDACTED***', $job->maskSecrets($job->getCmdline()));
    }

    public function testEnvFileIsRedactedButExecutionEnvFileIsNot(): void
    {
        $job = $this->job();

        $this->assertStringContainsString("PASS='***REDACTED***'", $job->envFile());
        $this->assertStringNotContainsString('s3 cret', $job->envFile());
        $this->assertStringContainsString("LOGIN='admin'", $job->envFile());
        $this->assertStringContainsString("PASS='s3 cret'", $job->executionEnvFile());
    }

    public function testLauncherScriptIsRedacted(): void
    {
        $script = $this->job()->launcherScript();

        $this->assertStringNotContainsString('cret', $script);
        $this->assertStringContainsString("export LOGIN='admin'", $script);
    }

    public function testLegacyPlaintextEnvironmentIsRestored(): void
    {
        $job = new Job();
        $job->restoreEnvironment(serialize($this->job()->getEnvironment()));

        $this->assertSame('s3 cret', $job->getEnv()['PASS']);
    }

    public function testUndecryptableEnvironmentRefusesToRun(): void
    {
        $broken = new ConfigField('PASS', 'password', 'PASS', '', '', 'garbage');
        $broken->setSealed(true);
        $job = new Job();
        $job->restoreEnvironment(serialize((new ConfigFields('env'))->addField($broken)));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cannot be decrypted');
        $job->environmentCheck();
    }
}
