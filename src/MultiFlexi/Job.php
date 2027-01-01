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

use Cron\CronExpression;
use MultiFlexi\Reporting\JobReport;
use MultiFlexi\Zabbix\Request\Metric as ZabbixMetric;
use MultiFlexi\Zabbix\Request\Packet as ZabbixPacket;

/**
 * Description of Job.
 *
 * @author vitex
 */
class Job extends DBEngine
{
    public const SCHEDULE_TYPE_ADHOC = 'adhoc';
    public const SCHEDULE_TYPE_ADHOC_WEB = 'adhoc-web';
    public const SCHEDULE_TYPE_ADHOC_CLI = 'adhoc-cli';
    public const SCHEDULE_TYPE_ADHOC_API = 'adhoc-api';
    public const SCHEDULE_TYPE_EVENT = 'event';
    public const SCHEDULE_TYPE_COMMAND_LINE = 'CommandLine';

    /**
     * Schedule types that represent a manually/explicitly triggered job (as opposed
     * to a job spawned by the cron scheduler for a RunTemplate's interval), and
     * therefore must not affect RunTemplate::next_schedule/last_schedule bookkeeping.
     */
    private const EXPIRY_GRACE = 60;
    private const ADHOC_SCHEDULE_TYPES = [
        self::SCHEDULE_TYPE_ADHOC,
        self::SCHEDULE_TYPE_ADHOC_WEB,
        self::SCHEDULE_TYPE_ADHOC_CLI,
        self::SCHEDULE_TYPE_ADHOC_API,
        self::SCHEDULE_TYPE_EVENT,
        self::SCHEDULE_TYPE_COMMAND_LINE,
    ];

    /**
     * Exit code of a job not launched because its company is disabled (EX_NOPERM).
     */
    public const EXIT_DENIED = 77;
    public executor $executor;
    public static array $intervalCode = [
        'y' => 'yearly',
        'm' => 'monthly',
        'w' => 'weekly',
        'd' => 'daily',
        'h' => 'hourly',
        'i' => 'minutly',
        'n' => 'disabled',
        'c' => 'custom',
    ];
    public static array $intervalSecond = [
        'n' => '0',
        'i' => '60',
        'h' => '3600',
        'd' => '86400',
        'w' => '604800',
        'm' => '2629743',
        'y' => '31556926',
    ];
    public static $intervalZabbix = [
        'n' => '0',
        'i' => 'm0-59',
        'h' => 'h0-23',
        'd' => 'm0',
        'w' => 'wd1',
        'm' => 'md1',
        'y' => '31556926',
    ];
    protected ?ZabbixSender $zabbixSender = null;
    protected ?Application $application = null;
    protected ?Company $company = null;
    protected ?RunTemplate $runTemplate;
    protected ?User $user = null;

    /**
     * Environment for Current Job.
     */
    private ConfigFields $environment;

    /**
     * Why the stored environment could not be decrypted (null = it is usable).
     */
    private ?\Throwable $environmentError = null;

    /**
     * Executed command line.
     */
    // private string $commandline;
    private JobReport $reporter;

    /**
     * Job Object.
     *
     * @param int   $identifier
     * @param array $options
     */
    public function __construct($identifier = null, $options = [])
    {
        $this->myTable = 'job';
        $this->nameColumn = '';
        $this->runTemplate = new RunTemplate();
        $this->environment = new ConfigFields(_('Job Env'));

        $this->reporter = new JobReport();

        if (\Ease\Shared::cfg('ZABBIX_SERVER')) {
            $this->zabbixSender = new ZabbixSender(\Ease\Shared::cfg('ZABBIX_SERVER'));
        }

        parent::__construct($identifier, $options);
        $this->setObjectName();
    }

    /**
     * Create New Job Record in database.
     *
     * @param ConfigFields $environment  Environment prepared for Job execution
     * @param \DateTime    $scheduled    Schedule Timestamp
     * @param string       $executor     Chosen Executor class name
     * @param string       $scheduleType Schedule type Info
     *
     * @return int new job ID
     */
    public function newJob(RunTemplate $runtemplate, ConfigFields $environment, \DateTime $scheduled, $executor = 'Native', $scheduleType = 'adhoc')
    {
        self::assertCompanyEnabled($runtemplate);
        $this->runTemplate = $runtemplate;
        $this->application = $this->getRunTemplate()->getApplication();
        $this->company = $this->getRunTemplate()->getCompany();

        // Ensure we always have a valid user ID
        $launchedByUserId = \Ease\Shared::user()->getMyKey();

        if (!$launchedByUserId) {
            throw new \Ease\Exception(_('Cannot create job without authenticated user. User ID is required.'));
        }

        $companyId = $this->getRunTemplate()->getDataValue('company_id');

        if (empty($companyId) && $this->company) {
            $companyId = $this->company->getMyKey();
        }

        // Resolve built-in date macros ({yesterday}, {last_month_start}, ...) before the env is stored
        // Log only field names: a template may also contain secret text (e.g. password fields)
        foreach (array_keys(Macros::resolveFields($environment)) as $envKey) {
            $this->addStatusMessage(sprintf(_('Macro resolved in %s'), $envKey), 'debug');
        }

        $this->setData([
            'runtemplate_id' => $runtemplate->getMyKey(),
            'company_id' => $companyId,
            'app_id' => $this->getRunTemplate()->getDataValue('app_id'),
            'env' => $this->sealEnvironment($environment),
            'exitcode' => null,
            'schedule' => $scheduled->format('Y-m-d H:i:s'),
            'schedule_type' => $scheduleType,
            'executor' => $executor,
            'launched_by' => $launchedByUserId,
            'task_id' => $this->getDataValue('task_id'),
        ], true);

        if (null === $this->getDataValue('company_id')) {
            $this->addStatusMessage(sprintf(_('Creating Job for Runtemplate #%d with NULL company_id. RT data: %s'), $runtemplate->getMyKey(), json_encode($runtemplate->getData())), 'warning');
        }

        $jobId = $this->insertToSQL();

        $environment->addField((new ConfigField('MULTIFLEXI_JOB_ID', 'integer', _('Job ID'), _('Number of job'), '', (string) $jobId))->setSource(\Ease\Euri::fromObject($this)));

        $this->updateToSQL(['env' => $this->sealEnvironment($environment), 'command' => $this->getRedactedCmdline()], ['id' => $jobId]);

        $this->reporter->setDataValue('phase', 'created');
        $this->reporter->setDataValue('job_id', $jobId);
        $this->reporter->setDataValue('app_id', $this->getApplication()->getMyKey());
        $this->reporter->setDataValue('app_name', $this->getApplication()->getDataValue('name'));
        $this->reporter->setDataValue('company_id', $this->getRunTemplate()->getDataValue('company_id'));
        $this->reporter->setDataValue('company_name', $this->getCompany()->getDataValue('name'));
        $this->reporter->setDataValue('company_code', $this->getCompany()->getDataValue('slug'));
        $this->reporter->setDataValue('runtemplate_id', $runtemplate->getMyKey());
        $this->reporter->setDataValue('runtemplate_name', $this->getRuntemplate()->getRecordName());
        $this->reporter->setDataValue('executor', $executor);

        if (\Ease\Shared::cfg('ZABBIX_SERVER')) {
            $this->reportToZabbix('multiflexi.job.lld', null, true);
        }

        return $jobId;
    }

    public function restoreEnvironment(string $env): void
    {
        try {
            $this->environment->addFields($this->openStore()->open($env));
            $this->environmentError = null;
        } catch (\UnexpectedValueException $e) {
            $this->addStatusMessage(_('Envirnoment unserialization Error'), 'error');
        } catch (\Throwable $e) {
            // Keep the record readable for listings; environmentCheck() refuses to run it.
            $this->environmentError = $e;
            $this->addStatusMessage(sprintf(_('Environment of job #%d cannot be decrypted'), (int) $this->getMyKey()), 'error');
        }
    }

    /**
     * Environment in its stored form.
     *
     * @throws \RuntimeException when encryption is enabled but not usable
     */
    private function sealEnvironment(ConfigFields $environment): string
    {
        if ($this->environmentError !== null) {
            throw new \RuntimeException(_('Environment which could not be decrypted must not be overwritten'), 0, $this->environmentError);
        }

        $enabled = Security\EncryptionState::isEnabled();
        $encryption = self::newEncryption();

        if ($enabled) {
            $encryption->ensureKey(Security\JobEnvironmentStore::KEY_NAME);
        }

        return (new Security\JobEnvironmentStore(new Security\SecretCipher($encryption, Security\JobEnvironmentStore::KEY_NAME), $enabled))->seal($environment);
    }

    /**
     * Reading does not depend on the encryption switch.
     */
    private function openStore(): Security\JobEnvironmentStore
    {
        return new Security\JobEnvironmentStore(new Security\SecretCipher(self::newEncryption(), Security\JobEnvironmentStore::KEY_NAME), false);
    }

    /**
     * A throwaway engine provides the connection, see Credential::getEncryptor().
     */
    private static function newEncryption(): Security\DataEncryption
    {
        return new Security\DataEncryption((new Credata())->getPdo());
    }

    /**
     * Replace secret values of the current environment found in a text.
     */
    public function maskSecrets(string $text): string
    {
        return Security\JobEnvironmentStore::mask($text, $this->environment);
    }

    public function updateEnvironment(ConfigFields $environment): void
    {
        if (empty($this->environment)) {
            //   $this->loadJobEnvironment();
        }

        $this->environment->addFields($environment);
        $this->storeEnvironment($this->environment);
    }

    public function storeEnvironment(ConfigFields $environment): int
    {
        return $this->saveToSQL(['env' => $this->sealEnvironment($environment)], ['id' => $this->getMyKey()]);
    }

    /**
     * Begin the Job.
     *
     * @return int Job ID
     */
    public function runBegin()
    {
        $appId = $this->getApplication()->getMyKey();
        $companyId = $this->getCompany()->getMyKey();
        $this->setObjectName();
        $sqlLogger = LogToSQL::singleton();
        $sqlLogger->setCompany($companyId);
        $sqlLogger->setApplication($appId);

        if (null === $this->runTemplate) {
            throw new \Ease\Exception(_('No RunTemplate prepared'));
        }

        if ($this->runTemplate->getMyKey() === 0) {
            throw new \Ease\Exception(_('No RunTemplate prepared'));
        }

        $this->environmentCheck();
        $this->ensureFiles();
        // TODO: Refresh Expirable Credentials here
        self::sanitizeResultFile($this->environment, $this->application);
        $this->environment->applyMacros();

        if (isset($this->executor) === false) {
            $executorClass = '\\MultiFlexi\\Executor\\'.$this->getDataValue('executor');
            $this->executor = new $executorClass($this);
        } else {
            $this->executor->setJob($this);
        }

        $jobId = $this->getMyKey();

        $this->reporter->setDataValue('phase', 'jobStart');
        $this->reporter->setDataValue('job_id', $this->getMyKey());
        $this->reporter->setDataValue('executor', $this->getDataValue('executor'));
        $this->reporter->setDataValue('begin', (new \DateTime())->format('Y-m-d H:i:s'));
        $this->reporter->setDataValue('interval', $this->getRuntemplate()->getDataValue('cron'));
        $this->reporter->setDataValue('interval_seconds', Scheduler::codeToSeconds($this->getRuntemplate()->getDataValue('interv'), $this->getRuntemplate()->getDataValue('cron')));
        $this->reporter->setDataValue('app_name', $this->getApplication()->getRecordName());
        $this->reporter->setDataValue('app_id', $this->getApplication()->getMyKey());
        $this->reporter->setDataValue('runtemplate_id', $this->getRuntemplate()->getMyKey());
        $this->reporter->setDataValue('runtemplate_name', $this->getRuntemplate()->getRecordName());
        $this->reporter->setDataValue('launched_by_id', (int) \Ease\Shared::user()->getMyKey());
        $this->reporter->setDataValue('launched_by', empty(\Ease\Shared::user()->getUserLogin()) ? 'cron' : \Ease\Shared::user()->getUserLogin());

        $this->reporter->setDataValue('scheduled', $this->getDataValue('schedule'));
        $this->reporter->setDataValue('schedule_type', $this->getDataValue('schedule_type'));
        $this->reporter->setDataValue('company_id', $this->getCompany()->getMyKey());
        $this->reporter->setDataValue('company_name', $this->getCompany()->getDataValue('name'));
        $this->reporter->setDataValue('company_code', $this->getCompany()->getDataValue('slug'));

        if ($this->getRuntemplate()->getDataValue('cron')) {
            $cron = new CronExpression((string) $this->getRuntemplate()->getDataValue('cron'));
            $startTime = $cron->getNextRunDate(new \DateTime(), 0, true);
        }

        if (\Ease\Shared::cfg('ZABBIX_SERVER')) {
            $this->reportToZabbix('job-['.$this->getCompany()->getDataValue('slug').'-'.$this->getApplication()->getDataValue('code').'-'.$this->getRuntemplate()->getMyKey().']');
        }

        /* Preserve used Envirnoment */
        $beginNow = (new \DateTime())->format('Y-m-d H:i:s');

        $this->updateToSQL([
            'id' => $this->getMyKey(),
            'env' => $this->sealEnvironment($this->environment),
            'command' => $this->executorCommandForStorage(),
            'runtemplate_id' => $this->getRuntemplate()->getMyKey(),
            'begin' => new \Envms\FluentPDO\Literal(\Ease\Shared::cfg('DB_CONNECTION') === 'sqlite' ? "date('now')" : 'NOW()'),
            // The job is really running now, an earlier deferral no longer applies
            'block_reason' => null,
            'blocked_at' => null,
        ]);

        // updateToSQL() writes 'begin' straight to the DB via a raw SQL literal,
        // it never touches $this->data, so getDataValue('begin') stayed null for
        // the rest of the process (crashing the OTel export in runEnd()).
        $this->setDataValue('begin', $beginNow);

        // OpenTelemetry metrics export
        if (\Ease\Shared::cfg('OTEL_ENABLED') && class_exists('\\MultiFlexi\\Telemetry\\OtelMetricsExporter')) {
            try {
                $otelExporter = new \MultiFlexi\Telemetry\OtelMetricsExporter();
                $otelExporter->recordJobStart(
                    $jobId,
                    $this->getApplication()->getMyKey(),
                    $this->getApplication()->getRecordName(),
                    $this->getCompany()->getMyKey(),
                    $this->getCompany()->getRecordName(),
                    $this->getRuntemplate()->getMyKey(),
                    $this->getRuntemplate()->getRecordName(),
                );
                $otelExporter->flush();
            } catch (\Throwable $e) {
                $this->addStatusMessage(sprintf(_('OTel export failed: %s'), $e->getMessage()), 'debug');
            }
        }

        return $jobId;
    }

    /**
     * Action at Job run finish.
     *
     * @param string $stdout Job Output
     * @param string $stderr Job error output
     *
     * @return int
     */
    public function runEnd(int $statusCode, string $stdout, string $stderr)
    {
        $sqlLogger = LogToSQL::singleton();
        $sqlLogger->setCompany(0);
        $sqlLogger->setApplication(0);

        $resultfile = $this->environment->getFieldByCode('RESULT_FILE') ? $this->environment->getFieldByCode('RESULT_FILE')->getValue() : '';
        // Captured before storeJobArtifact() below deletes the file on disk once it's stored as an artifact.
        $resultFileContent = file_exists($resultfile) ? file_get_contents($resultfile) : '';

        foreach ($this->application->getResultFiles($this->environment) as $matchedFile) {
            $description = $this->getArtifactDescription($matchedFile);
            $this->storeJobArtifact($matchedFile, $description);
        }

        $this->reporter->setDataValue('phase', 'jobDone');
        $this->reporter->setDataValue('job_id', $this->getMyKey());
        $this->reporter->setDataValue('data', $resultFileContent);
        $this->reporter->setDataValue('version', $this->getApplication()->getDataValue('version'));
        $this->reporter->setDataValue('exitcode', $statusCode);
        $appDescription = $this->getApplication()->exitCodeDescription($statusCode);
        // When the application documents the code, append its description to the generic meaning;
        // otherwise exitCodeDescription() already fell back to the same generic text — don't duplicate it
        $exitcodeDescription = $this->getApplication()->hasExitCode($statusCode)
            ? trim($this->executor->meaning().' '.$appDescription)
            : $appDescription;
        $this->reporter->setDataValue('exitcode_description', $exitcodeDescription);
        $this->reporter->setDataValue('scheduled', $this->getDataValue('schedule'));
        $this->reporter->setDataValue('end', (new \DateTime())->format('Y-m-d H:i:s'));
        $this->reporter->setDataValue('runtemplate_id', $this->getRuntemplate()->getMyKey());
        $this->reporter->setDataValue('result_file', $resultfile);
        $this->reporter->setDataValue('pid', $this->executor->getPid());

        if (\Ease\Shared::cfg('ZABBIX_SERVER')) {
            $this->reportToZabbix('job-['.$this->getCompany()->getDataValue('slug').'-'.$this->getApplication()->getDataValue('code').'-'.$this->getRuntemplate()->getMyKey().']');
        }

        $this->setData([
            'pid'      => $this->executor->getPid(),
            'command'  => $this->executorCommandForStorage(),
            'exitcode' => $statusCode,
        ]);

        $this->performActions($statusCode === 0 ? 'success' : 'fail');

        // OpenTelemetry metrics export
        if (\Ease\Shared::cfg('OTEL_ENABLED') && class_exists('\\MultiFlexi\\Telemetry\\OtelMetricsExporter')) {
            try {
                $beginValue = $this->getDataValue('begin');
                $begin = $beginValue ? new \DateTime($beginValue) : new \DateTime();
                $end = new \DateTime();
                $duration = $end->getTimestamp() - $begin->getTimestamp();

                $otelExporter = new \MultiFlexi\Telemetry\OtelMetricsExporter();
                $otelExporter->recordJobEnd($statusCode, (float) $duration, $this->otelJobAttributes());
                $otelExporter->flush();
            } catch (\Throwable $e) {
                $this->addStatusMessage(sprintf(_('OTel export failed: %s'), $e->getMessage()), 'debug');
            }
        }

        // Prepare runtemplate updates
        $rtUpdate = [];

        // Only update scheduling timestamps for cron-scheduled jobs
        // Ad-hoc jobs (manually triggered from web/CLI/API) must not affect automatic scheduling
        $scheduleType = $this->getDataValue('schedule_type');

        if (!self::isAdhocScheduleType($scheduleType)) {
            $rtUpdate['next_schedule'] = null;
            $rtUpdate['last_schedule'] = $this->getRunTemplate()->getDataValue('next_schedule');
        }

        // Always update job counters (for all job types)
        if ($statusCode) {
            $rtUpdate['failed_jobs_count'] = $this->getRunTemplate()->getDataValue('failed_jobs_count') + 1;
        } else {
            $rtUpdate['successfull_jobs_count'] = $this->getRunTemplate()->getDataValue('successfull_jobs_count') + 1;
        }

        if (!empty($rtUpdate)) {
            $this->getRunTemplate()->updateToSQL($rtUpdate, ['id' => $this->getRunTemplate()->getMyKey()]);
        }

        $result = $this->updateToSQL([
            'pid'         => $this->executor->getPid(),
            'end'         => new \Envms\FluentPDO\Literal(\Ease\Shared::cfg('DB_CONNECTION') === 'sqlite' ? "date('now')" : 'NOW()'),
            'app_version' => $this->getApplication()->getDataValue('version'),
            'exitcode'    => $statusCode,
        ], ['id' => $this->getMyKey()]);

        $this->updateTaskState($statusCode);

        return $result;
    }

    /**
     * Finalize a Job that was blocked before it ever ran (e.g. the Phase 2
     * credential-availability gate in the executor) so it stops looking like
     * a still-pending job to Scheduler::initializeScheduling(), which only
     * resets a stuck run_template.next_schedule when it finds no job with
     * `exitcode IS NULL` for that schedule slot.
     *
     * Unlike runEnd(), this never touches $this->executor (never initialized
     * for a job that didn't run) and does not scan for artifacts, report to
     * Zabbix/OTel, or touch job counters/next_schedule directly — the regular
     * healing tick picks those up once exitcode is no longer null.
     */
    public function markUnexecuted(int $exitCode): void
    {
        $now = new \Envms\FluentPDO\Literal(\Ease\Shared::cfg('DB_CONNECTION') === 'sqlite' ? "date('now')" : 'NOW()');

        $this->updateToSQL([
            'begin'    => $now,
            'end'      => $now,
            'exitcode' => $exitCode,
        ], ['id' => $this->getMyKey()]);
    }

    /**
     * Was this job given up because a credential was unavailable, without ever running?
     */
    public function isBlockedNeverExecuted(): bool
    {
        return (int) $this->getDataValue('exitcode') === 75 && !empty($this->getDataValue('block_reason'));
    }

    /**
     * Is this an interval (cron) job whose successor takes over its work?
     * Manual and event-triggered jobs are not: they have no time limit.
     */
    public function isPeriodic(): bool
    {
        if (self::isAdhocScheduleType($this->getDataValue('schedule_type'))) {
            return false;
        }

        $taskId = (int) $this->getDataValue('task_id');

        if ($taskId > 0) {
            return (new Task($taskId))->getDataValue('origin') !== Task::ORIGIN_EVENT;
        }

        return !\in_array((string) $this->getRuntemplate()?->getDataValue('interv'), ['', 'n'], true);
    }

    /**
     * May the user ask for another run of this job? Only a blocked job which
     * no successor replaces.
     */
    public function isRerunnable(): bool
    {
        return $this->isBlockedNeverExecuted() && !$this->isPeriodic();
    }

    /**
     * Until when a periodic job may still be launched.
     *
     * @return null|\DateTime null when the job has no time limit
     */
    public function getExpiry(): ?\DateTime
    {
        if (!$this->isPeriodic()) {
            return null;
        }

        $scheduled = new \DateTime((string) $this->getDataValue('schedule'));
        $taskId = (int) $this->getDataValue('task_id');

        if ($taskId > 0) {
            $expiry = (new Task($taskId))->getExpiry();

            // A startup delay longer than the deadline must not kill every job
            return $expiry === null ? null : max($expiry, $scheduled);
        }

        // Custom cron has no Task: the window ends when the successor is due
        $runTemplate = $this->getRuntemplate();
        $interv = (string) $runTemplate->getDataValue('interv');
        $expression = $interv === 'c' ? (string) $runTemplate->getDataValue('cron') : (Scheduler::$intervCron[$interv] ?? '');

        if (!\Cron\CronExpression::isValidExpression($expression)) {
            return null;
        }

        return \DateTime::createFromInterface((new \Cron\CronExpression($expression))->getNextRunDate($scheduled));
    }

    /**
     * Give up a periodic job whose time window has passed before it could start.
     *
     * @return bool true when the job was closed and must not be launched
     */
    public function denyWhenExpired(): bool
    {
        if (!empty($this->getDataValue('begin'))) {
            return false;
        }

        $expiry = $this->getExpiry();

        // The last credential check is planned exactly at the expiry
        if ($expiry === null || time() <= $expiry->getTimestamp() + self::EXPIRY_GRACE) {
            return false;
        }

        $reason = sprintf(_('Time window passed at %s; the next run takes over'), $expiry->format('Y-m-d H:i:s'));
        $previous = (string) $this->getDataValue('block_reason');
        $this->updateToSQL([
            'block_reason' => $previous === '' ? $reason : $reason.' ('.$previous.')',
            'blocked_at' => (new \DateTime())->format('Y-m-d H:i:s'),
        ], ['id' => $this->getMyKey()]);
        $this->markUnexecuted(75);

        $taskId = (int) $this->getDataValue('task_id');

        if ($taskId > 0) {
            $task = new Task($taskId);

            if (\in_array($task->getDataValue('state'), [Task::STATE_OPEN, Task::STATE_RUNNING], true)) {
                $task->markFailed();
            }
        }

        $this->addStatusMessage(sprintf(_('Job #%d was not launched: %s'), (int) $this->getMyKey(), $reason), 'warning');

        return true;
    }

    /**
     * Return a blocked, never executed job to the pending state so it can be
     * scheduled again. The stored environment is kept, so the job runs with the
     * same inputs (e.g. the values of the triggering event).
     *
     * @return bool false when the job is not a blocked non-periodic one and was
     *              left untouched
     */
    public function resetForRerun(): bool
    {
        if (!$this->isRerunnable()) {
            return false;
        }

        $reset = ['begin' => null, 'end' => null, 'exitcode' => null, 'block_reason' => null, 'blocked_at' => null];
        $this->updateToSQL($reset, ['id' => $this->getMyKey()]);

        foreach ($reset as $column => $value) {
            $this->setDataValue($column, $value);
        }

        if ((int) $this->getDataValue('task_id') > 0) {
            (new Task((int) $this->getDataValue('task_id')))->reopen();
        }

        return true;
    }

    /**
     * Low-cardinality attribute set for OpenTelemetry job counters/histogram.
     *
     * Deliberately excludes job-instance-unique reporter fields (job_id, pid,
     * begin/end/scheduled timestamps, raw result data, result file paths, ...):
     * each distinct attribute combination becomes its own permanent metric
     * series, so unique-per-job values would turn every counter into an
     * ever-growing set of one-sample series that rate()/increase() can never
     * aggregate over.
     *
     * @return array<string, mixed>
     */
    private function otelJobAttributes(): array
    {
        return array_intersect_key($this->reporter->getData(), array_flip([
            'app_id',
            'app_name',
            'company_id',
            'company_name',
            'runtemplate_id',
            'runtemplate_name',
            'exitcode',
        ]));
    }

    /**
     * Update the parent Task state after job completion.
     * Schedules a retry job when the budget allows.
     */
    private function updateTaskState(int $statusCode): void
    {
        $taskId = (int) $this->getDataValue('task_id');

        if ($taskId === 0) {
            return;
        }

        $task = new Task($taskId);

        if ($statusCode === 0) {
            $task->fulfill($this);

            return;
        }

        // A job blocked before it ever ran (credential unavailable, …) is not a
        // failed attempt. For an event obligation there is no successor window,
        // so keep it pending and let the eventor dispatch it again when the
        // service is back instead of ending the paid order here.
        if ($this->isBlockedNeverExecuted() && $task->isEvent()) {
            // The gap grows with the time already waited (60 s .. 15 min), so a
            // permanently broken credential does not spawn a job every minute.
            $task->reopenForRetry($task->getDeferUntilAvailableTime(Task::EVENT_RETRY_MIN_GAP));
            $this->addStatusMessage(
                sprintf(_('Task #%d kept open: job #%d was blocked before it ran'), $taskId, (int) $this->getMyKey()),
                'info',
            );

            return;
        }

        $task->incrementAttempts();

        // The application may say that repeating this exit code is pointless.
        $final = !$this->isBlockedNeverExecuted() && $this->isFinalExitCode($statusCode);
        $nextRetry = $final ? null : $task->getNextRetryTime();

        if ($nextRetry !== null && $this->getRunTemplate()->isCompanyEnabled()) {
            $retryJob = new self();
            $retryJob->setDataValue('task_id', $taskId);
            $retryJob->prepareJob(
                $this->getRunTemplate(),
                $this->environment,
                $nextRetry,
                $this->getDataValue('executor') ?? 'Native',
                $this->getDataValue('schedule_type') ?? 'cron',
            );
        } elseif ($task->isEvent() && ($final || !$task->canRetry())) {
            $error = $final
                ? sprintf(_('job #%d ended with exit code %d which the application marks as not retryable'), (int) $this->getMyKey(), $statusCode)
                : sprintf(_('gave up after %d attempts, last job #%d ended with exit code %d'), (int) $task->getDataValue('attempts'), (int) $this->getMyKey(), $statusCode);
            $task->markDead($error);
            $this->addStatusMessage(sprintf(_('Task #%d is dead: %s'), $taskId, $error), 'error');
        } else {
            $task->markFailed();
        }
    }

    /**
     * Whether the application declares this exit code with "retry": false.
     *
     * Undeclared exit codes stay retryable.
     */
    private function isFinalExitCode(int $statusCode): bool
    {
        $appId = (int) $this->getRunTemplate()->getDataValue('app_id');

        if ($appId === 0) {
            return false;
        }

        // One row per language
        $rows = $this->getFluentPDO()->from('app_exit_codes')
            ->where(['app_id' => $appId, 'exit_code' => $statusCode])
            ->fetchAll();

        return !empty($rows) && empty(array_filter(array_column($rows, 'retry')));
    }

    /**
     * Check App Provisioning state.
     */
    public function isProvisioned(int $runtemplateId): bool
    {
        $appCompany = new RunTemplate($runtemplateId);
        $appInfo = $appCompany->getAppInfo();

        return (bool) $appInfo['prepared'];
    }

    /**
     * @see https://datatables.net/examples/advanced_init/column_render.html
     *
     * @return string Column rendering
     */
    public function columnDefs()
    {
        return <<<'EOD'

"columnDefs": [
           // { "visible": false,  "targets": [ 0 ] }
        ]
,

EOD;
    }

    /**
     * Prepare Job for run.
     *
     * @param RunTemplate  $runTemplate RunTempate to use
     * @param ConfigFields $envOverride use to change default env [env with info]
     * @param \DateTime    $scheduled   Time to launch
     * @param string       $executor    Executor Class Name
     *
     * @return string ????
     */
    /**
     * True for any schedule_type that represents a manual/explicit trigger
     * (web, CLI, API, or an explicit future CommandLine schedule) rather than
     * a cron-scheduler-spawned job for a RunTemplate's interval.
     */
    public static function isAdhocScheduleType(?string $scheduleType): bool
    {
        return \in_array($scheduleType, self::ADHOC_SCHEDULE_TYPES, true);
    }

    public function prepareJob(RunTemplate $runTemplate, ConfigFields $envOverride, \DateTime $scheduled, string $executor = 'Native', string $scheduleType = 'adhoc'): string
    {
        $outline = '';
        self::assertCompanyEnabled($runTemplate);
        $this->runTemplate = $runTemplate;
        $appId = $this->getRunTemplate()->getDataValue('app_id');
        $companyId = $this->getRunTemplate()->getDataValue('company_id');

        $this->application = $this->getRunTemplate()->getApplication();
        LogToSQL::singleton()->setApplication($appId);

        $this->company = $this->getRunTemplate()->getCompany();
        $this->setDataValue('executor', $executor);

        $this->setupEnvironment($envOverride);
        $createdJobId = null;
        $restoreNextSchedule = !self::isAdhocScheduleType($scheduleType);
        $previousNextSchedule = $restoreNextSchedule ? $runTemplate->getDataValue('next_schedule') : null;
        // Before the transaction: creating the key needs a write of its own
        // (and SQLite allows a single writer only).
        if (Security\EncryptionState::isEnabled()) {
            self::newEncryption()->ensureKey(Security\JobEnvironmentStore::KEY_NAME);
        }

        $pdo = $this->getPdo();
        $transactionStarted = false;

        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $transactionStarted = true;
        }

        try {
            $createdJobId = $this->newJob($runTemplate, $this->environment, $scheduled, $executor, $scheduleType);
            $this->loadFromSQL($createdJobId);

            $this->reporter->setDataValue('phase', 'prepared');
            $this->reporter->setDataValue('job_id', $this->getMyKey());
            $this->reporter->setDataValue('app_id', $appId);
            $this->reporter->setDataValue('app_name', $this->getApplication()->getDataValue('name'));
            $this->reporter->setDataValue('begin', null);
            $this->reporter->setDataValue('end', null);
            $this->reporter->setDataValue('scheduled', $scheduled->format('Y-m-d H:i:s'));
            $this->reporter->setDataValue('schedule_type', $scheduleType);
            $this->reporter->setDataValue('company_id', $companyId);
            $this->reporter->setDataValue('company_name', $this->getCompany()->getDataValue('name'));
            $this->reporter->setDataValue('company_code', $this->getCompany()->getDataValue('code'));
            $this->reporter->setDataValue('runtemplate_id', $runTemplate->getMyKey());
            $this->reporter->setDataValue('exitcode', null);
            $this->reporter->setDataValue('executor', $executor);
            $this->reporter->setDataValue('launched_by_id', (int) \Ease\Shared::user()->getMyKey());
            $this->reporter->setDataValue('launched_by', empty(\Ease\Shared::user()->getUserLogin()) ? 'cron' : \Ease\Shared::user()->getUserLogin());
            $this->reporter->setDataValue('interval', $runTemplate->getDataValue('interv'));
            $this->reporter->setDataValue('interval_seconds', Scheduler::codeToSeconds($runTemplate->getDataValue('interv'), $runTemplate->getDataValue('cron')));

            if (\Ease\Shared::cfg('ZABBIX_SERVER')) {
                // TODO $this->reportToZabbix('job-['.$this->getCompany()->getDataValue('slug').'-'.$this->getApplication()->getDataValue('code').'-'.$this->getRuntemplate()->getMyKey().']');
            }

            // Automatically schedule the job for execution
            $this->scheduleJobRun($scheduled);

            if ($transactionStarted && $pdo->inTransaction()) {
                $pdo->commit();
            }
        } catch (\Throwable $exception) {
            if ($transactionStarted && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            if ($createdJobId !== null && !$transactionStarted) {
                try {
                    $this->deleteFromSQL(['id' => $createdJobId]);
                } catch (\Throwable) {
                    $this->addStatusMessage(sprintf(_('Failed to clean up orphaned job #%d'), $createdJobId), 'error');
                }
            }

            if ($restoreNextSchedule) {
                try {
                    $runTemplate->updateToSQL(['next_schedule' => $previousNextSchedule], ['id' => $runTemplate->getMyKey()]);
                } catch (\Throwable) {
                    $this->addStatusMessage(sprintf(_('Failed to restore next_schedule for runtemplate #%d'), $runTemplate->getMyKey()), 'error');
                }
            }

            throw $exception;
        }

        return $outline;
    }

    /**
     * Schedule job execution.
     *
     * @param string $logLevel level for the "Scheduling job" status message —
     *                         callers that only re-confirm an already-pending
     *                         job (no new schedule row created) should pass
     *                         'debug' to avoid logging the same line every tick
     *
     * @return int schedule ID
     */
    public function scheduleJobRun(\DateTime $when, string $logLevel = 'info'): int
    {
        $this->addStatusMessage(_('Scheduling job').': '.$when->format('Y-m-d H:i:s'), $logLevel);
        $scheduler = new Scheduler();

        return $scheduler->addJob($this, $when);
    }

    /**
     * Report a credential availability failure to all configured observability channels
     * (SQL log, Zabbix, OpenTelemetry) without actually running the job.
     *
     * Called from the executor when a Phase 2 check blocks or defers a job.
     */
    public function reportCredentialBlocked(\MultiFlexi\CredentialCheckResult $result, string $credentialName): void
    {
        $now = (new \DateTime())->format('Y-m-d H:i:s');

        $blockReason = sprintf(
            _('Credential %s not available (%s): %s'),
            $credentialName,
            $result->state->value,
            $result->message,
        );

        // Persist on the job row itself so the web UI and API can show *why*
        // a job never ran, not just that it's still pending. Previously this
        // reason only lived in the transient $reporter object below and in
        // Zabbix/OTel — invisible from the job list/detail pages.
        if ($this->getMyKey()) {
            $this->updateToSQL([
                'block_reason' => $blockReason,
                'blocked_at' => $now,
            ], ['id' => $this->getMyKey()]);
        }

        $this->reporter->setDataValue('phase', 'credentialBlocked');
        $this->reporter->setDataValue('job_id', $this->getMyKey());
        $this->reporter->setDataValue('begin', $now);
        $this->reporter->setDataValue('end', $now);
        $this->reporter->setDataValue('exitcode', 75); // EX_TEMPFAIL
        $this->reporter->setDataValue('exitcode_description', $blockReason);

        $runTemplate = $this->getRuntemplate();

        if ($runTemplate !== null) {
            $this->reporter->setDataValue('runtemplate_id', $runTemplate->getMyKey());
            $this->reporter->setDataValue('runtemplate_name', $runTemplate->getRecordName());
        }

        $app     = $this->getApplication();
        $company = $this->getCompany();

        if ($app) {
            $this->reporter->setDataValue('app_id', $app->getMyKey());
            $this->reporter->setDataValue('app_name', $app->getRecordName());
        }

        if ($company) {
            $this->reporter->setDataValue('company_id', $company->getMyKey());
            $this->reporter->setDataValue('company_name', $company->getDataValue('name'));
            $this->reporter->setDataValue('company_code', $company->getDataValue('slug'));
        }

        $this->addStatusMessage(
            sprintf(_('Job #%d blocked by credential %s (%s): %s'), $this->getMyKey(), $credentialName, $result->state->value, $result->message),
            'warning',
        );

        if (\Ease\Shared::cfg('ZABBIX_SERVER') && $app && $company && $runTemplate) {
            $this->reportToZabbix('job-['.$company->getDataValue('slug').'-'.$app->getDataValue('code').'-'.$runTemplate->getMyKey().']');
        }

        if (\Ease\Shared::cfg('OTEL_ENABLED') && class_exists('\\MultiFlexi\\Telemetry\\OtelMetricsExporter')) {
            try {
                $otelExporter = new \MultiFlexi\Telemetry\OtelMetricsExporter();
                $otelExporter->recordJobEnd(75, 0.0, $this->otelJobAttributes());
                $otelExporter->flush();
            } catch (\Throwable $e) {
                $this->addStatusMessage(sprintf(_('OTel export failed: %s'), $e->getMessage()), 'debug');
            }
        }
    }

    /**
     * Finalize a job whose executor process died before it could record a result
     * (PHP fatal error, kill signal, out of memory) and report it like any failure.
     *
     * Does nothing when the job already has a result or waits in the queue for
     * another attempt (e.g. deferred by an unavailable credential).
     *
     * @param int    $exitCode exit code of the executor process (non-zero)
     * @param string $reason   first line of its stderr; only the error kind is used
     *
     * @return bool true when the job was finalized here
     */
    public function reportCrashed(int $exitCode, string $reason = ''): bool
    {
        $jobId = (int) $this->getMyKey();

        if ($jobId === 0 || $exitCode === 0) {
            return false;
        }

        $row = $this->getFluentPDO()->from('job')->where('id', $jobId)->fetch();

        if (!$row || $row['exitcode'] !== null) {
            return false;
        }

        if ((int) $this->getFluentPDO()->from('schedule')->where('job', $jobId)->count() > 0) {
            return false;
        }

        $now = (new \DateTime())->format('Y-m-d H:i:s');
        // Only the kind of the error: raw stderr may carry secrets (URLs with credentials,
        // tokens) and must not leave for Zabbix, OTel or the status log.
        $description = trim(sprintf(_('Executor process ended with code %d without result'), $exitCode).' '.self::errorKind($reason));

        // The exitcode IS NULL condition lets a concurrent finalization win
        $this->updateToSQL([
            'begin' => empty($row['begin']) ? $now : $row['begin'],
            'end' => $now,
            'exitcode' => $exitCode,
        ], ['id' => $jobId, 'exitcode' => null]);

        $this->setDataValue('exitcode', $exitCode);
        $runTemplate = $this->getRuntemplate();
        $app = $this->getApplication();
        $company = $this->getCompany();

        foreach ([
            'phase' => 'jobCrashed',
            'job_id' => $jobId,
            'begin' => empty($row['begin']) ? $now : $row['begin'],
            'end' => $now,
            'exitcode' => $exitCode,
            'exitcode_description' => $description,
            'runtemplate_id' => $runTemplate?->getMyKey(),
            'runtemplate_name' => $runTemplate?->getRecordName(),
            'app_id' => $app?->getMyKey(),
            'app_name' => $app?->getRecordName(),
            'company_id' => $company?->getMyKey(),
            'company_name' => $company?->getDataValue('name'),
            'company_code' => $company?->getDataValue('slug'),
        ] as $key => $value) {
            $this->reporter->setDataValue($key, $value);
        }

        $this->addStatusMessage(sprintf(_('Job #%d crashed: %s'), $jobId, $description), 'error');

        if (\Ease\Shared::cfg('ZABBIX_SERVER') && $app && $company && $runTemplate) {
            $this->reportToZabbix('job-['.$company->getDataValue('slug').'-'.$app->getDataValue('code').'-'.$runTemplate->getMyKey().']');
        }

        if ($runTemplate !== null && $runTemplate->getMyKey()) {
            $rtUpdate = ['failed_jobs_count' => (int) $runTemplate->getDataValue('failed_jobs_count') + 1];

            if (!self::isAdhocScheduleType($row['schedule_type'])) {
                $rtUpdate['next_schedule'] = null;
                $rtUpdate['last_schedule'] = $runTemplate->getDataValue('next_schedule');
            }

            $runTemplate->updateToSQL($rtUpdate, ['id' => $runTemplate->getMyKey()]);
        }

        $this->updateTaskState($exitCode);

        return true;
    }

    /**
     * Reduce an error message to its kind, e.g. "Fatal error TypeError". Never returns
     * any other part of the message.
     */
    public static function errorKind(string $message): string
    {
        $kind = preg_match('/\b(Fatal error|Parse error|Segmentation fault|Out of memory)\b/i', $message, $error) ? $error[1] : '';

        if (preg_match('/Allowed memory size/i', $message)) {
            $kind = trim($kind.' memory limit');
        }

        if (preg_match('/Uncaught ((?:[A-Z][A-Za-z0-9]*\\\\)*(?:[A-Z][A-Za-z0-9]*)?(?:Error|Exception))\b/', $message, $class)) {
            $kind = trim($kind.' '.$class[1]);
        }

        return $kind;
    }

    /**
     * Send Job phase Message to Zabbix.
     *
     * @param string $itemKey destination zabbix item name
     *
     * @return bool send result
     */
    public function reportToZabbix(string $itemKey, ?string $overrideHost = null, bool $lldMode = false): bool
    {
        $packet = new ZabbixPacket();

        $companyHost = $this->getRunTemplate()->getCompany()->getDataValue('zabbix_host');

        // ?: not ??: the company form stores an empty string when no override is given
        $hostname = $overrideHost ?: $companyHost ?: \Ease\Shared::cfg('ZABBIX_HOST', gethostname());

        if ($lldMode) {
            $zabbixMetric = json_encode([array_change_key_case($this->reporter->getData(), \CASE_UPPER)]);
        } else {
            $zabbixMetric = json_encode($this->reporter->getData());
        }

        if ($zabbixMetric) {
            $packet->addMetric((new ZabbixMetric($itemKey, $zabbixMetric))->withHostname($hostname));

            // file_put_contents('/tmp/zabbix-' . $this->zabbixMessageData['phase'] .'-'. $this->getMyKey().'-'. time().'.json' , json_encode($this->zabbixMessageData));

            try {
                $result = $this->zabbixSender->send($packet);

                if ($this->debug) {
                    $this->addStatusMessage('Data Sent To Zabbix: '.$itemKey.' '.json_encode($this->reporter->getData()), 'debug');
                }
            } catch (\Exception $exc) {
                $result = false;
            }
        } else {
            $this->addStatusMessage('Problem Jsonizing of '.serialize($this->reporter->getData()), 'debug');
        }

        return (bool) $result;
    }

    /**
     * Refuse a job of a disabled company.
     *
     * @throws JobDeniedException
     */
    private static function assertCompanyEnabled(RunTemplate $runTemplate): void
    {
        if (!$runTemplate->isCompanyEnabled()) {
            throw new JobDeniedException(sprintf(
                _('RunTemplate #%d cannot run: company #%d is disabled'),
                (int) $runTemplate->getMyKey(),
                (int) $runTemplate->getDataValue('company_id'),
            ));
        }
    }

    /**
     * Close a queued job whose company was disabled after the job had been scheduled.
     *
     * The job is finished without launching anything, without actions and without a retry.
     *
     * @return bool true when the job was denied
     */
    public function denyWhenCompanyDisabled(): bool
    {
        $runTemplate = $this->getRuntemplate();

        if ($runTemplate === null || $runTemplate->isCompanyEnabled()) {
            return false;
        }

        $reason = sprintf(_('Company #%d is disabled'), (int) $runTemplate->getDataValue('company_id'));
        $this->updateToSQL([
            'block_reason' => $reason,
            'blocked_at' => (new \DateTime())->format('Y-m-d H:i:s'),
        ], ['id' => $this->getMyKey()]);
        $this->markUnexecuted(self::EXIT_DENIED);

        if ((int) $this->getDataValue('task_id') > 0) {
            (new Task((int) $this->getDataValue('task_id')))->markFailed();
        }

        $this->addStatusMessage(sprintf(_('Job #%d was not launched: %s'), (int) $this->getMyKey(), $reason), 'warning');

        return true;
    }

    /**
     * Perform Job.
     */
    public function performJob(): void
    {
        if ($this->denyWhenCompanyDisabled()) {
            return;
        }

        $this->runBegin();

        try {
            $this->executor->launchJob();
            $exitCode = $this->executor->getExitCode();
            $stdout = $this->executor->getOutput();
            $stderr = $this->executor->getErrorOutput();
        } catch (\Throwable $e) {
            $exitCode = 255;
            $stdout = '';
            $stderr = $e->getMessage();
        }

        $this->runEnd($exitCode, $stdout, $stderr);
    }

    /**
     * Obtain Full Job Command Line.
     *
     * @return string command line
     */
    public function getCmdline()
    {
        return $this->application->getDataValue('executable').' '.$this->getCmdParams();
    }

    /**
     * Command line with secrets masked, for storage and display.
     */
    public function getRedactedCmdline(): string
    {
        return $this->maskSecrets($this->application->getDataValue('executable').' '.$this->getCmdParams(true));
    }

    /**
     * Executors able to redact field by field do so; the command line of the
     * others is searched for known secrets.
     */
    private function executorCommandForStorage(): string
    {
        $command = $this->executor->commandline();

        return method_exists($this->executor, 'redactedCommandline') ? $this->executor->redactedCommandline() : $this->maskSecrets($command);
    }

    /**
     * Obtain Job Command Line Parameters.
     *
     * @return string command line parameters
     */
    public function getCmdParams(bool $redact = false)
    {
        $cmdparams = $this->application->getDataValue('cmdparams');

        foreach ($this->environment as $envKey => $field) {
            $value = $redact ? Security\JobEnvironmentStore::display($field) : $field->getValue();

            // Only replace if value is not empty and doesn't contain unresolved macros
            if ($value && !preg_match('/\{[A-Z_]+\}/', (string) $value)) {
                $cmdparams = str_replace('{'.$envKey.'}', str_replace(' ', '\\ ', (string) $value), (string) $cmdparams);
            }
        }

        return $cmdparams;
    }

    /**
     * Obtain Job Output.
     *
     * @return string job output
     */
    public function getOutput(): string
    {
        return (new JobOutputLine())->getOutputString((int) $this->getMyKey(), 'stdout');
    }

    /**
     * Obtain Job Error Output.
     *
     * @return string job StdErr
     */
    public function getErrorOutput(): string
    {
        return (new JobOutputLine())->getOutputString((int) $this->getMyKey(), 'stderr');
    }

    /**
     * Obtain Job output lines of any type (stdout, stderr, info, warning, …).
     */
    public function getOutputByType(string $type): string
    {
        return (new JobOutputLine())->getOutputString((int) $this->getMyKey(), $type);
    }

    public function cleanUp(): void
    {
        // TODO: Delete Uploaded files if any
    }

    /**
     * #Generate Job Launcher.
     *
     * @return string
     */
    public function launcherScript()
    {
        $launcher[] = '#!/bin/bash';
        $launcher[] = '';
        $launcher[] = '# '.\Ease\Shared::appName().' v'.\Ease\Shared::AppVersion().' job #'.$this->getMyKey().' launcher. Generated '.(new \DateTime())->format('Y-m-d H:i:s').' for company: '.self::singleLine((string) $this->company->getDataValue('name'));
        $launcher[] = '';

        foreach ($this->environment->getFields() as $key => $field) {
            if (!self::isVariableName((string) $key)) {
                continue;
            }

            $launcher[] = '';
            $launcher[] = '# Source '.self::singleLine($this->maskSecrets($field->getSource()));
            $launcher[] = 'export '.$key.'='.escapeshellarg($this->maskSecrets(Security\JobEnvironmentStore::display($field)));
            $launcher[] = '# '.self::singleLine($this->maskSecrets($field->getDescription()));
        }

        $launcher[] = '';
        $launcher[] = $this->launcherCommand();

        return implode("\n", $launcher);
    }

    /**
     * The script exports every value, so its command only refers to the
     * variables. A command using placeholders must be a plain list of words
     * and must not run a program which parses its arguments again
     * (bash -c ..., ssh host ...).
     *
     * @throws \DomainException
     */
    private function launcherCommand(): string
    {
        // Masked before the substitution: masking must not touch variable names.
        $params = $this->maskSecrets((string) $this->application->getDataValue('cmdparams'));
        $executable = $this->maskSecrets((string) $this->application->getDataValue('executable'));

        foreach (array_keys($this->environment->getFields()) as $key) {
            if (!self::isVariableName((string) $key) || !str_contains($params, '{'.$key.'}')) {
                continue;
            }

            if (!self::isPlainCommand($this->application->getDataValue('executable').' '.$this->application->getDataValue('cmdparams'))) {
                throw new \DomainException(_('Launcher script cannot be generated: placeholders are supported in plain commands only'));
            }

            $params = str_replace('{'.$key.'}', '"${'.$key.'}"', $params);
        }

        return $executable.' '.$params;
    }

    private static function isPlainCommand(string $command): bool
    {
        if (preg_match('#^[A-Za-z0-9_ ./:=,@%+{}-]*$#D', $command) !== 1) {
            return false;
        }

        foreach (explode(' ', $command) as $word) {
            if (preg_match('/^(ba|da|z|k|c|tc|fi)?sh$|^(eval|source|exec|command|ssh|su|sudo|doas|runuser|env|xargs|watch|parallel|script|busybox|nohup|timeout|docker|podman|kubectl|awk|sed|find|node|perl|php|python|ruby)[0-9.]*$|^\.$/', basename($word) === '' ? $word : basename($word)) === 1) {
                return false;
            }
        }

        return true;
    }

    private static function isVariableName(string $name): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) === 1;
    }

    private static function singleLine(string $text): string
    {
        return str_replace(["\r", "\n"], ' ', $text);
    }

    /**
     * Current Job Environment.
     *
     * @return array<string, string>
     */
    public function getEnv(): array
    {
        return $this->environment->getEnvArray();
    }

    /**
     * Gives Full Environment with Full info.
     *
     * @return array Environment with metadata
     */
    public function getModulesEnvironment(): ConfigFields
    {
        $jobEnvironment = new ConfigFields($this->getMyKey() ? \Ease\Euri::fromObject($this) : _('Job environment'));

        \Ease\Functions::loadClassesInNamespace('MultiFlexi\\Env');
        $injectors = \Ease\Functions::classesInNamespace('MultiFlexi\\Env');

        foreach ($injectors as $injector) {
            $injectorClass = '\\MultiFlexi\\Env\\'.$injector;
            $jobEnvironment->addFields((new $injectorClass($this))->getEnvironment());
        }

        return $jobEnvironment;
    }

    /**
     * Sanitize all result file paths in the job environment.
     *
     * Ensures that output file paths referenced by environment variables
     * point to the temp directory. Uses artifact definitions from the
     * application's app_artifacts table to identify which env vars
     * represent result files, with RESULT_FILE as a legacy fallback.
     *
     * @param ConfigFields     $jobEnvironment Job environment to sanitize
     * @param null|Application $application    Application with artifact definitions
     *
     * @return ConfigFields Sanitized job environment
     */
    public static function sanitizeResultFile(ConfigFields $jobEnvironment, ?Application $application = null): ConfigFields
    {
        $sanitizedCodes = [];

        // Legacy: always sanitize RESULT_FILE for backward compatibility
        $resultFileField = $jobEnvironment->getFieldByCode('RESULT_FILE');

        if ($resultFileField && !empty($resultFileField->getValue())) {
            $resultFileField->setValue(self::tmpfilepath($resultFileField->getValue()));
            $sanitizedCodes[] = 'RESULT_FILE';
        }

        // Sanitize env fields whose values match artifact path patterns
        if ($application && $application->getMyKey()) {
            $artifactDefs = $application->getFluentPDO()
                ->from('app_artifacts')
                ->where('app_id', $application->getMyKey())
                ->fetchAll();

            $artifactPatterns = array_filter(array_column($artifactDefs, 'path'));

            if (!empty($artifactPatterns)) {
                foreach ($jobEnvironment as $code => $field) {
                    if (\in_array($code, $sanitizedCodes, true)) {
                        continue;
                    }

                    $value = $field->getValue();

                    if (empty($value)) {
                        continue;
                    }

                    // Skip absolute paths (already resolved) and non-file types
                    if ($value[0] === \DIRECTORY_SEPARATOR) {
                        continue;
                    }

                    if ($field->getType() === 'file-path') {
                        continue; // file-path type is for input files
                    }

                    // Replace unresolved macros {VAR_NAME} with a generic placeholder for matching
                    $matchValue = preg_replace('/\{[A-Z_0-9]+\}/', 'PLACEHOLDER', $value);

                    foreach ($artifactPatterns as $pattern) {
                        if (@preg_match('/'.$pattern.'/', $matchValue) === 1) {
                            $field->setValue(self::tmpfilepath($value));
                            $sanitizedCodes[] = $code;

                            break;
                        }
                    }
                }
            }
        }

        return $jobEnvironment;
    }

    /**
     * Path to tmp/file.
     *
     * @param string $tmpfile raw tmp/file
     *
     * @return string sane tmp/file
     */
    public static function tmpfilepath(string $tmpfile): string
    {
        // Stream wrappers (php://stdout, file://, etc.) are valid PHP I/O targets; leave them as-is.
        if (str_contains($tmpfile, '://')) {
            return $tmpfile;
        }

        if ($tmpfile[0] !== \DIRECTORY_SEPARATOR) {
            $tmpfile = Defaults::$MULTIFLEXI_TMP.\DIRECTORY_SEPARATOR.$tmpfile;
        }

        return $tmpfile === sys_get_temp_dir() ? $tmpfile.\DIRECTORY_SEPARATOR.\Ease\Functions::randomString() : $tmpfile;
    }

    /**
     * Generate Environment for current Job.
     */
    public function compileEnv(): array
    {
        return $this->getModulesEnvironment()->applyMacros()->getEnvArray();
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function takeData(array $data): int
    {
        parent::takeData($data);

        if ($this->getDataValue('env')) {
            $this->restoreEnvironment($this->getDataValue('env'));
        }

        if ($this->getDataValue('executor')) {
            $executorClass = '\\MultiFlexi\\Executor\\'.$this->getDataValue('executor');

            if (class_exists($executorClass)) {
                $this->executor = new $executorClass($this);
            } else {
                $this->addStatusMessage(sprintf(_('Requested Executor %s not availble'), $executorClass), 'warning');
            }
        }

        return \count($data);
    }

    /**
     * .env file content with secrets masked, for display and download.
     */
    public function envFile(): string
    {
        return $this->composeEnvFile(static fn (ConfigField $field, ConfigFields $all): string => str_replace("'", "'\\''", Security\JobEnvironmentStore::mask(Security\JobEnvironmentStore::display($field), $all)));
    }

    /**
     * .env file content with real values. For executors only: the result must
     * never reach the UI, API output or logs.
     */
    public function executionEnvFile(): string
    {
        $this->environmentCheck();

        return $this->composeEnvFile(static fn (ConfigField $field): string => (string) $field->getValue());
    }

    private function composeEnvFile(callable $render): string
    {
        $fields = new ConfigFields('env');

        foreach ([$this->runTemplate->credentialsEnvironment(), $this->environment] as $source) {
            foreach ($source->getFields() as $field) {
                $fields->addField(clone $field);
            }
        }

        $launcher[] = '# '.\Ease\Shared::appName().' v'.\Ease\Shared::AppVersion().' Job 🏁 #'.$this->getMyKey().' environment. Generated '.(new \DateTime())->format('Y-m-d H:i:s').' for company: '.self::singleLine((string) $this->getCompany()->getDataValue('name'));
        $launcher[] = '';

        foreach ($fields->getFields() as $key => $field) {
            if (self::isVariableName((string) $key)) {
                // One line per variable: a value must not be able to add another one.
                $launcher[$key] = $key."='".self::singleLine($render($field, $fields))."'";
            }
        }

        ksort($launcher);

        return implode("\n", $launcher);
    }

    /**
     * Perform Actions For any mode.
     *
     * @param mixed $mode
     * @param string success | fail
     */
    public function performActions($mode): void
    {
        $actions = $this->runTemplate->getDataValue($mode) ? unserialize($this->runTemplate->getDataValue($mode)) : [];
        $modConf = new ModConfig();
        $actConf = new \MultiFlexi\ActionConfig();
        $modConfigs = $actConf->getRuntemplateConfig($this->runTemplate->getMyKey())->where('mode', $mode)->fetchAll();

        foreach ($actions as $action => $enabled) {
            $actionClass = '\\MultiFlexi\\Action\\'.$action;

            if ($enabled && class_exists($actionClass)) {
                $actionHandler = new $actionClass($this->runTemplate);
                $actionHandler->setData($modConf->getModuleConf($action));

                foreach ($modConfigs as $modConfig) {
                    if ($action === $modConfig['module']) {
                        $actionHandler->setDataValue($modConfig['keyname'], $modConfig['value']);
                    }
                }

                $actionHandler->perform($this);
            }
        }
    }

    public function getNextJobId(bool $keepApp = true, bool $keepRuntemplate = true, bool $keepCompnay = true): int
    {
        $condition = [];

        if ($keepApp) {
            $condition['app_id'] = $this->getDataValue('app_id');
        }

        if ($keepRuntemplate) {
            $condition['runtemplate_id'] = $this->getDataValue('runtemplate_id');
        }

        if ($keepCompnay) {
            $condition['company_id'] = $this->getDataValue('company_id');
        }

        $nextJobId = $this->listingQuery()->select('id', true)->where($condition)->where('id > '.$this->getMyKey())->orderBy('id')->limit(1)->fetchColumn();

        return $nextJobId ? $nextJobId : 0;
    }

    public function getPreviousJobId(bool $keepApp = true, bool $keepRuntemplate = true, bool $keepCompnay = true): int
    {
        $condition = [];

        if ($keepApp) {
            $condition['app_id'] = $this->getDataValue('app_id');
        }

        if ($keepRuntemplate) {
            $condition['runtemplate_id'] = $this->getDataValue('runtemplate_id');
        }

        if ($keepCompnay) {
            $condition['company_id'] = $this->getDataValue('company_id');
        }

        $prevJobId = $this->listingQuery()->select('id', true)->where($condition)->where('id < '.$this->getMyKey())->orderBy('id DESC')->limit(1)->fetchColumn();

        return $prevJobId ? $prevJobId : 0;
    }

    public function getEnvironment(): ConfigFields
    {
        return $this->environment;
    }

    /**
     * Set PID of the running job.
     */
    public function setPid(int $pid): void
    {
        $this->setDataValue('pid', $pid);
        $this->reporter->setDataValue('pid', $pid);
    }

    public function setEnvironment(ConfigFields $environment): self
    {
        $this->environment = $environment;

        return $this;
    }

    public function todaysCond(string $column = 'begin'): string
    {
        $databaseType = $this->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME);

        switch ($databaseType) {
            case 'mysql':
                $cond = ('DATE('.$column.') = CURDATE()');

                break;
            case 'sqlite':
                $cond = ('DATE('.$column.') = DATE(\'now\')');

                break;
            case 'pgsql':
                $cond = ('DATE('.$column.') = CURRENT_DATE');

                break;
            case 'sqlsrv':
                $cond = ('CAST('.$column.' AS DATE) = CAST(GETDATE() AS DATE)');

                break;

            default:
                throw new \Exception('Unsupported database type '.$databaseType);
        }

        return $cond;
    }

    public function getJobEnvironment(): ConfigFields
    {
        // Assembly Enviromnent from
        // 0 Current - default
        // 1 Company
        // 2 Runtemplate

        $jobEnvironment = new ConfigFields(sprintf(_('Job #%d'), $this->getMyKey()));
        $jobEnvironment->addFields($this->getCompany()->getEnvironment());
        $jobEnvironment->addFields($this->getRunTemplate()->getEnvironment());

        return $jobEnvironment;
    }

    public function setCompany(Company $company): void
    {
        $this->company = $company;
    }

    public function setApplication(Application $app): void
    {
        $this->application = $app;
    }

    public function setRunTemplate(RunTemplate $runtemplate): self
    {
        $this->runTemplate = $runtemplate;

        return $this;
    }

    public function isScheduled(): int
    {
        return \count($this->scheduledJobInfo());
    }

    public function scheduledJobInfo(): array
    {
        $scheduler = new Scheduler();

        return $scheduler->listingQuery()
            ->where('job', $this->getMyKey())
            ->leftJoin('job ON job.id = schedule.job')->select(['job.schedule_type'])
            ->leftJoin('runtemplate ON runtemplate.id = job.runtemplate_id')->select(['runtemplate.name AS runtemplate_name', 'runtemplate.id AS runtemplate_id', 'runtemplate.last_schedule'])
            ->orderBy('schedule.after')
            ->fetchAll();
    }

    /**
     * Delete job from database with proper runtemplate counter updates.
     *
     * This method:
     * 1. Determines if the job is orphaned (not started, not scheduled)
     * 2. For non-orphaned completed jobs, decrements appropriate runtemplate counters
     * 3. Deletes related schedule entries
     * 4. Deletes the job record
     *
     * Orphaned jobs: Jobs without begin time and no schedule entry
     * Non-orphaned jobs: Jobs that were executed (have begin time)
     *
     * @param null|array|int $data Optional data for deletion (inherited from parent)
     *
     * @return bool Success status
     */
    public function deleteFromSQL($data = null): bool
    {
        $jobId = (\is_int($data) ? $data : (\is_array($data) ? $this->getMyKey($data) : $this->getMyKey()));

        if (!$jobId) {
            $this->addStatusMessage(_('Cannot delete job without ID'), 'error');

            return false;
        }

        // Load current job data
        $this->loadFromSQL($jobId);

        $runtemplateId = $this->getDataValue('runtemplate_id');
        $exitcode = $this->getDataValue('exitcode');
        $begin = $this->getDataValue('begin');

        // Determine if job contributed to runtemplate statistics
        // Only jobs that were started (have begin time) AND completed (have exitcode) count
        $shouldUpdateCounters = ($begin !== null && $exitcode !== null);

        if ($shouldUpdateCounters && $runtemplateId) {
            try {
                // Load runtemplate to update counters
                $runTemplate = new RunTemplate($runtemplateId);

                if ($runTemplate->getMyKey()) {
                    $updates = [];

                    // Decrement appropriate counter based on exit code
                    if ((int) $exitcode === 0) {
                        $currentCount = (int) $runTemplate->getDataValue('successfull_jobs_count');

                        if ($currentCount > 0) {
                            $updates['successfull_jobs_count'] = $currentCount - 1;
                        }
                    } else {
                        $currentCount = (int) $runTemplate->getDataValue('failed_jobs_count');

                        if ($currentCount > 0) {
                            $updates['failed_jobs_count'] = $currentCount - 1;
                        }
                    }

                    if (!empty($updates)) {
                        $runTemplate->updateToSQL($updates, ['id' => $runtemplateId]);
                        $this->addStatusMessage(_('Updated runtemplate counters after job deletion'), 'debug');
                    }
                }
            } catch (\Exception $e) {
                $this->addStatusMessage(sprintf(_('Failed to update runtemplate counters: %s'), $e->getMessage()), 'warning');
                // Continue with deletion even if counter update fails
            }
        }

        // Delete related schedule entries
        try {
            $scheduler = new Scheduler();
            $scheduleEntries = $scheduler->listingQuery()->where('job', $jobId)->fetchAll();

            foreach ($scheduleEntries as $entry) {
                $scheduler->deleteFromSQL((int) $entry['id']);
            }

            if (!empty($scheduleEntries)) {
                $this->addStatusMessage(
                    sprintf(_('Deleted %d schedule entries'), \count($scheduleEntries)),
                    'debug',
                );
            }
        } catch (\Exception $e) {
            $this->addStatusMessage(
                sprintf(_('Failed to delete schedule entries: %s'), $e->getMessage()),
                'warning',
            );
            // Continue with job deletion even if schedule cleanup fails
        }

        // Finally, delete the job itself using parent method
        // Parent method returns int (number of deleted rows) or bool, convert to bool
        $result = parent::deleteFromSQL($data);

        return (bool) $result;
    }

    public function environmentCheck(): void
    {
        if ($this->environmentError !== null) {
            throw new \RuntimeException(_('Job Environment cannot be decrypted'), 0, $this->environmentError);
        }

        if ($this->environment->count() === 0) {
            throw new \RuntimeException(_('Empty Job Environment'));
        }
    }

    public function ensureFiles(): void
    {
        foreach ($this->environment as $field) {
            if ($field->getType() === 'file-path') {
                if (file_exists($field->getValue()) === false) {
                    $fileSource = $field->getSource();

                    if (\Ease\Euri::validate($fileSource) && strstr($fileSource, 'FileStore')) {
                        $fileStore = \Ease\Euri::toObject($fileSource);
                        $fileStore->restoreFile();
                    }
                }
            }
        }
    }

    public function setupEnvironment(?ConfigFields $envOverride = null): void
    {
        $this->environment->addFields($this->getRunTemplate()->getEnvironment());
        $this->environment->addFields($this->getModulesEnvironment());

        if ($envOverride) {
            $this->environment->addFields($envOverride);
        }
    }

    /**
     * Update or obtain Job Environment.
     *
     * @param null|ConfigFields $env Environment to add
     *
     * @return ConfigFields Current Job Environment
     */
    public function environment(?ConfigFields $env = null): ConfigFields
    {
        if ($env) {
            $this->environment->addFields($env);
        }

        return $this->environment;
    }

    public function getApplication(): ?Application
    {
        if (null === $this->application) {
            $this->application = new Application($this->getDataValue('app_id'));
        } elseif (null === $this->application->getMyKey() || empty($this->application->getRecordName())) {
            $this->application->loadFromSQL($this->getDataValue('app_id'));
        }

        return $this->application;
    }

    /**
     * Localized description of this job's exit code as declared by the application
     * in its exitCodes definition (app_exit_codes table). Falls back to English,
     * then to 'Undocumented' when the code is not documented.
     *
     * @param null|string $lang Language code; null = current UI locale
     */
    public function getExitCodeDescription(?string $lang = null): string
    {
        $exitCode = $this->getDataValue('exitcode');

        if ($exitCode === null) {
            return _('Pending');
        }

        return $this->getApplication()->exitCodeDescription((int) $exitCode, $lang);
    }


    /**
     * Collect output data produced by this job, keyed by produces-name.
     *
     * Resolution by format:
     *   json  → decode RESULT_FILE or first matching artifact → return array
     *   text|url → return stdout string value (first 64 KB)
     *   file  → return the artifact content reference (content string)
     *
     * @return array<string, mixed>
     */
    public function collectProducedData(): array
    {
        $appId = $this->getApplication()->getMyKey();

        if (!$appId) {
            return [];
        }

        $producesRows = $this->getApplication()->getFluentPDO()
            ->from('app_produces')
            ->where('app_id', $appId)
            ->fetchAll();

        if (empty($producesRows)) {
            return [];
        }

        $result = [];

        $artifactor = new Artifact();

        foreach ($producesRows as $row) {
            $name = $row['name'];
            $format = $row['format'];
            $patterns = !empty($row['patterns_json']) ? json_decode($row['patterns_json'], true) : [];

            switch ($format) {
                case 'json':
                    $data = $this->resolveProducedJson($patterns, $artifactor);

                    if ($data !== null) {
                        $result[$name] = $data;
                    }

                    break;

                case 'text':
                case 'url':
                    $stdout = $this->getOutput();

                    if (!empty($stdout)) {
                        $result[$name] = substr($stdout, 0, 65536);
                    }

                    break;

                case 'file':
                    $artifact = $this->findArtifactByPatterns($patterns, $artifactor);

                    if ($artifact !== null) {
                        $result[$name] = $artifact['artifact'];
                    }

                    break;
            }
        }

        return $result;
    }

    /**
     * Decode the first artifact whose filename matches any of $patterns as JSON.
     * Falls back to RESULT_FILE if no artifact matches.
     *
     * @param array<string> $patterns
     *
     * @return null|array<mixed>
     */
    private function resolveProducedJson(array $patterns, Artifact $artifactor): ?array
    {
        if (!empty($patterns)) {
            $artifact = $this->findArtifactByPatterns($patterns, $artifactor);

            if ($artifact !== null) {
                $decoded = json_decode($artifact['artifact'], true);

                if (json_last_error() === \JSON_ERROR_NONE) {
                    return $decoded;
                }
            }
        }

        // Fallback: RESULT_FILE stored as artifact with filename matching resultfile
        $resultfileField = $this->environment->getFieldByCode('RESULT_FILE');

        if ($resultfileField && !empty($resultfileField->getValue())) {
            $artifacts = $artifactor->getFluentPDO()
                ->from('artifacts')
                ->where('job_id', $this->getMyKey())
                ->where('filename', basename($resultfileField->getValue()))
                ->fetch();

            if ($artifacts && !empty($artifacts['artifact'])) {
                $decoded = json_decode($artifacts['artifact'], true);

                if (json_last_error() === \JSON_ERROR_NONE) {
                    return $decoded;
                }
            }
        }

        return null;
    }

    /**
     * Find the first artifact for this job whose filename matches any of $patterns.
     *
     * @param array<string> $patterns
     *
     * @return null|array<string, mixed>
     */
    private function findArtifactByPatterns(array $patterns, Artifact $artifactor): ?array
    {
        $jobArtifacts = $artifactor->getFluentPDO()
            ->from('artifacts')
            ->where('job_id', $this->getMyKey())
            ->fetchAll();

        foreach ($jobArtifacts as $artifact) {
            $filename = $artifact['filename'] ?? '';

            foreach ($patterns as $pattern) {
                if (!empty($pattern) && @preg_match('/'.$pattern.'/', $filename) === 1) {
                    return $artifact;
                }
            }
        }

        return null;
    }
    public function getRuntemplate(): ?RunTemplate
    {
        if (null === $this->runTemplate) {
            $this->runTemplate = new RunTemplate($this->getDataValue('runtemplate_id'));
        } elseif (null === $this->runTemplate->getMyKey() || empty($this->runTemplate->getRecordName())) {
            $this->runTemplate->loadFromSQL($this->getDataValue('runtemplate_id'));
        }

        return $this->runTemplate;
    }

    public function getCompany(): ?Company
    {
        if (null === $this->company) {
            $this->company = new Company($this->getDataValue('company_id'));
        } elseif (null === $this->company->getMyKey() || empty($this->company->getRecordName())) {
            $this->company->loadFromSQL($this->getDataValue('company_id'));
        }

        return $this->company;
    }

    public function getUser(): ?User
    {
        if (null === $this->user) {
            $this->user = new User($this->getDataValue('user_id'));
        } elseif (null === $this->user->getMyKey() || empty($this->getRecordName())) {
            $this->user->loadFromSQL($this->getDataValue('user_id'));
        }

        return $this->user;
    }

    public function getReporter(): JobReport
    {
        return $this->reporter;
    }

    /**
     * Get the localized description for a result file from artifact definitions.
     *
     * Matches the result file basename against artifact path patterns from
     * app_artifacts and returns the localized description from
     * app_artifact_translations. Falls back to a generic description.
     *
     * @param string $resultFile Full path to the result file
     * @param string $lang       Language code for localization
     *
     * @return string Localized artifact description
     */
    private function getArtifactDescription(string $resultFile, string $lang = 'en'): string
    {
        $appId = $this->application ? $this->application->getMyKey() : null;

        if ($appId) {
            $artifactDefs = $this->application->getFluentPDO()
                ->from('app_artifacts')
                ->where('app_id', $appId)
                ->fetchAll();

            $basename = basename($resultFile);

            foreach ($artifactDefs as $artifactDef) {
                $pattern = $artifactDef['path'] ?? '';

                if (empty($pattern)) {
                    continue;
                }

                if (@preg_match('/'.$pattern.'/', $basename) === 1) {
                    $translation = $this->application->getFluentPDO()
                        ->from('app_artifact_translations')
                        ->where('app_artifact_id', $artifactDef['id'])
                        ->where('lang', $lang)
                        ->fetch();

                    if ($translation && !empty($translation['description'])) {
                        return $translation['description'];
                    }

                    // Try fallback to 'en' if requested language not found
                    if ($lang !== 'en') {
                        $fallback = $this->application->getFluentPDO()
                            ->from('app_artifact_translations')
                            ->where('app_artifact_id', $artifactDef['id'])
                            ->where('lang', 'en')
                            ->fetch();

                        if ($fallback && !empty($fallback['description'])) {
                            return $fallback['description'];
                        }
                    }

                    break;
                }
            }
        }

        return sprintf(_('Result file from job execution: %s'), basename($resultFile));
    }

    private function storeJobArtifact(string $resultfile, string $description): void
    {
        $artifactor = new Artifact();

        // Create artifact for result file if it exists
        if (!empty($resultfile) && file_exists($resultfile)) {
            try {
                $resultContent = file_get_contents($resultfile);

                if ($resultContent !== false) {
                    $contentType = \function_exists('mime_content_type') ? mime_content_type($resultfile) : 'text/plain';
                    $artifactId = $artifactor->createArtifact(
                        $this->getMyKey(),
                        $resultContent,
                        basename($resultfile),
                        $contentType,
                        $description,
                    );

                    if ($artifactId) {
                        // Content is now preserved as an artifact in the database; free the disk copy.
                        unlink($resultfile);
                    }
                }
            } catch (\Exception $e) {
                $this->addStatusMessage(sprintf(_('Failed to create artifact for result file %s: %s'), $resultfile, $e->getMessage()), 'warning');
            }
        }
    }
}
