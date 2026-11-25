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

    public function testShortAndEmbeddedSecretsAreRedacted(): void
    {
        $job = $this->job();
        $job->getEnvironment()->addField(new ConfigField('LOGIN', 'string', 'LOGIN', '', '', 'x-s3 cret'));
        $this->assertStringNotContainsString('cret', $job->getRedactedCmdline());
        $this->assertStringNotContainsString('cret', $job->envFile());

        $job->getEnvironment()->addField(new ConfigField('PASS', 'password', 'PASS', '', '', 'ab'));
        $this->assertStringEndsWith('--pass ***REDACTED***', $job->getRedactedCmdline());
    }

    public function testLauncherScriptCannotBeInjected(): void
    {
        $job = $this->job();
        $job->getEnvironment()
            ->addField(new ConfigField('EVIL', 'string', 'EVIL', "desc\nrm -rf /", '', "a'; touch /tmp/x; '"))
            ->addField(new ConfigField('BAD;id', 'string', 'BAD', '', '', 'x'));
        $script = $job->launcherScript();

        $this->assertStringContainsString('export EVIL='.escapeshellarg("a'; touch /tmp/x; '"), $script);
        $this->assertStringNotContainsString("\nrm -rf", $script);
        $this->assertStringNotContainsString('BAD;id', $script);
    }

    public function testLauncherCommandRefersToVariables(): void
    {
        $job = $this->job();
        $job->getEnvironment()->addField(new ConfigField('LOGIN', 'string', 'LOGIN', '', '', '$(touch /tmp/x)'));
        $lines = explode("\n", $job->launcherScript());

        $this->assertSame('tool --user "${LOGIN}" --pass "${PASS}"', end($lines));
    }

    public function testLauncherPassesValuesVerbatim(): void
    {
        $job = $this->job();
        $evil = '$(touch /tmp/mf-x) `id` * "q" \'a\'';
        $job->getEnvironment()->addField(new ConfigField('LOGIN', 'string', 'LOGIN', '', '', $evil));
        $job->getApplication()->setDataValue('executable', 'echo');
        $job->getApplication()->setDataValue('cmdparams', '{LOGIN} a{LOGIN}b {UNKNOWN}');

        $process = new \Symfony\Component\Process\Process(['bash', '-c', $job->launcherScript()]);
        $process->mustRun();

        $this->assertSame($evil.' a'.$evil.'b {UNKNOWN}', trim($process->getOutput()));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unsafeCommands')]
    public function testLauncherRefusesPlaceholdersInNonPlainCommands(string $executable, string $params): void
    {
        $job = $this->job();
        $job->getApplication()->setDataValue('executable', $executable);
        $job->getApplication()->setDataValue('cmdparams', $params);

        $this->expectException(\DomainException::class);
        $job->launcherScript();
    }

    public static function unsafeCommands(): array
    {
        return [
            ['tool', "-c 'x {LOGIN}'"], ['tool', '-c "x {LOGIN}"'], ['tool', '\"{LOGIN}'], ['tool', '`x {LOGIN}`'], ['tool', '$(x {LOGIN})'],
            ['tool', "x\n{LOGIN}"], ['tool', '{LOGIN} | x'], ['tool', '{LOGIN}; x'], ['tool', '<({LOGIN})'],
            ["bash -c 'x", "{LOGIN}'"], ['/bin/bash -c', '{LOGIN}'], ['ssh', 'host x {LOGIN}'], ['/usr/bin/env', 'sh -c {LOGIN}'], ['python3.12', '-c {LOGIN}'],
        ];
    }

    public function testLauncherKeepsQuotedTemplateWithoutPlaceholders(): void
    {
        $job = $this->job();
        $job->getApplication()->setDataValue('executable', 'tool --key=s3\ cret');
        $job->getApplication()->setDataValue('cmdparams', '--x "s3 cret" \'y\'');
        $lines = explode("\n", $job->launcherScript());

        $this->assertSame('tool --key=***REDACTED*** --x "***REDACTED***" \'y\'', end($lines));
    }

    public function testEnvFileValueCannotAddVariable(): void
    {
        $job = $this->job();
        $job->getEnvironment()
            ->addField(new ConfigField('LOGIN', 'string', 'LOGIN', '', '', "it's\nLD_PRELOAD=evil"))
            ->addField(new ConfigField("A\nB", 'string', 'X', '', '', 'x'));

        foreach ([$job->envFile(), $job->executionEnvFile()] as $file) {
            $this->assertDoesNotMatchRegularExpression('/^(LD_PRELOAD|B)=/m', $file);
        }

        $this->assertStringContainsString("LOGIN='it'\\''s LD_PRELOAD=evil'", $job->envFile());
    }

    public function testNativeExecutorDoesNotLeakProcessEnvironmentIntoJob(): void
    {
        putenv('MF_TEST_PROCESS_ONLY=leak');

        try {
            $job = $this->job();
            $executor = new \MultiFlexi\Executor\Native($job);

            $this->assertSame('leak', $executor->environment->getEnvArray()['MF_TEST_PROCESS_ONLY']);
            $executor->commandline();
            $this->assertArrayNotHasKey('MF_TEST_PROCESS_ONLY', $job->getEnv());
            $this->assertStringNotContainsString('cret', $executor->redactedCommandline());
        } finally {
            putenv('MF_TEST_PROCESS_ONLY');
        }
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
