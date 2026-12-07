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
 * Description of Application.
 *
 * @author vitex
 */
class Application extends DBEngine
{
    public const SCHEMA_URI = 'https://multiflexi.eu/schema/application.json';

    public ?string $lastModifiedColumn = null;
    public Company $company;
    public static string $appSchema = __DIR__.'/../../schema/application.json';

    /**
     * @param mixed                $identifier
     * @param array<string, mixed> $options
     */
    public function __construct($identifier = null, array $options = [])
    {
        $this->keyword = 'app';
        $this->myTable = 'apps';
        $this->createColumn = 'DatCreate';
        $this->lastModifiedColumn = 'DatUpdate';
        $this->keyword = 'app';
        $this->nameColumn = 'name';
        parent::__construct($identifier, $options);
        $this->company = new Company();
    }

    /**
     * @return \MultiFlexi\Company
     */
    public function getCompany()
    {
        return $this->company;
    }

    /**
     * Check data before accepting.
     */
    #[\Override]
    public function takeData(array $data): int
    {
        unset($data['$schema'], $data['produces'], $data['consumes'], $data['csrf_token']);
        // TODO: Process somehow in future
        // Absent "enabled" means "not given" (e.g. manifest import): keep the stored state
        if (\array_key_exists('enabled', $data)) {
            $data['enabled'] = (int) filter_var($data['enabled'], \FILTER_VALIDATE_BOOLEAN);
        }

        if (\array_key_exists('name', $data) && empty($data['name'])) {
            $this->addStatusMessage(_('Name is empty'), 'warning');
        }

        if (\array_key_exists('imageraw', $_FILES) && !empty($_FILES['imageraw']['name'])) {
            $uploadfile = sys_get_temp_dir().'/'.basename($_FILES['imageraw']['name']);

            if (move_uploaded_file($_FILES['imageraw']['tmp_name'], $uploadfile)) {
                $data['image'] = 'data:'.mime_content_type($uploadfile).';base64,'.base64_encode(file_get_contents($uploadfile));
                unlink($uploadfile);
                unset($data['imageraw']);
            }
        }

        //        if ((array_key_exists('uuid', $data) === false) || empty($data['uuid'])) {
        //            $data['uuid'] = \Ease\Functions::guidv4();
        //        }

        // An empty code is "not given": never store '' (the column is UNIQUE) nor
        // overwrite an existing code. insertToSQL() generates one for new records.
        if (\array_key_exists('code', $data) && trim((string) $data['code']) === '') {
            unset($data['code']);
        }

        $data['image'] = \array_key_exists('image', $data) ? (string) ($data['image']) : '';

        unset($data['class']);

        return parent::takeData($data);
    }

    /**
     * Code of the application; generated from its executable or name when not set.
     */
    public function getCode(): string
    {
        $data = $this->getData();

        return empty($data['code']) ? self::generateCode((string) (empty($data['executable']) ? $data['name'] ?? '' : $data['executable'])) : (string) $data['code'];
    }

    /**
     * Derive a short application code (max. 8 characters), unique among $usedCodes.
     *
     * Same algorithm as the app code migration, so codes keep their established look.
     *
     * @param string        $source    executable (path allowed) or application name
     * @param array<string> $usedCodes codes that are already taken
     */
    public static function generateCode(string $source, array $usedCodes = []): string
    {
        $plain = (string) preg_replace('/[^A-Z0-9_-]/', '', strtoupper(basename($source)));
        $base = substr(substr($plain, -7), 0, 6);

        if ($base === '') {
            $base = 'APP';
        }

        $used = array_flip(array_map('strtoupper', $usedCodes));
        $code = $base;

        for ($try = 1; isset($used[$code]); ++$try) {
            $code = substr($base, 0, min(5, 8 - \strlen((string) $try))).$try;
        }

        return $code;
    }

    /**
     * Insert the application; generates its code when none was given.
     * A new application is enabled unless stated otherwise.
     *
     * @param null|array<string, mixed> $data
     */
    #[\Override]
    public function insertToSQL($data = null)
    {
        if (null === $data) {
            $data = $this->getData();
        }

        if (empty($data['code'])) {
            $data['code'] = $this->uniqueCode($data);
            $this->setDataValue('code', $data['code']);
        }

        if (!isset($data['enabled'])) {
            $data['enabled'] = 1;
            $this->setDataValue('enabled', 1);
        }

        return parent::insertToSQL($data);
    }

    /**
     * Generate a code not used by any other application in the database.
     *
     * @param array<string, mixed> $data application record
     */
    private function uniqueCode(array $data): string
    {
        $used = [];

        foreach ($this->getFluentPDO()->from('apps')->select('code', true)->where('code IS NOT NULL')->fetchAll() as $row) {
            $used[] = (string) $row['code'];
        }

        return self::generateCode((string) (empty($data['executable']) ? $data['name'] ?? '' : $data['executable']), $used);
    }

    public function getUuid()
    {
        return \Ease\Functions::guidv4();
    }

    /**
     * Check command's availbility.
     *
     * @param string $command
     *
     * @return bool check result
     */
    public function checkExcutable($command)
    {
        //        new \Symfony\Component\Process\ExecutableFinder(); TODO

        $status = true;

        if ($command[0] === '/') {
            if (file_exists($command) === false) {
                $this->addStatusMessage(sprintf(_('Executable %s does not exist'), $command), 'warning');
                $status = false;
            }
        } else {
            $executable = self::findBinaryInPath($command);

            if (empty($executable)) {
                $this->addStatusMessage(sprintf(_('Executable %s does not exist in search PATH %s'), $command, getenv('PATH')), 'warning');
                $status = false;
            } else {
                if (is_executable($executable) === false) {
                    $this->addStatusMessage(sprintf(_('file %s is not executable'), $command), 'warning');
                    $status = false;
                }
            }
        }

        return $status;
    }

    /**
     * Find real path for given binary name.
     *
     * @param string $binary full realpath
     *
     * @return string
     */
    public static function findBinaryInPath($binary)
    {
        $found = null;

        if ($binary[0] === '/') {
            $found = file_exists($binary) && is_executable($binary) ? $binary : null;
        } else {
            foreach (strstr(getenv('PATH'), ':') ? explode(':', getenv('PATH')) : [getenv('PATH')] as $pathDir) {
                $candidat = ((substr($pathDir, -1) === '/') ? $pathDir : $pathDir.'/').$binary;

                if (file_exists($candidat) && is_executable($candidat)) {
                    $found = $candidat;

                    break;
                }
            }
        }

        return $found;
    }

    /**
     * @param string $binary
     *
     * @return bool
     */
    public static function doesBinaryExist($binary)
    {
        return ($binary[0] === '/') ? file_exists($binary) : self::isBinaryInPath($binary);
    }

    /**
     * @param string $binary
     *
     * @return bool
     */
    public static function isBinaryInPath($binary)
    {
        return !empty(self::findBinaryInPath($binary));
    }

    /**
     * For "platform" return applications by config fields.
     *
     * @param string $platform AbraFlexi|Pohoda
     *
     * @return array
     */
    public function getPlatformApps($platform)
    {
        $platformApps = [];
        $confField = new Conffield();

        foreach ($this->listingQuery() as $appId => $appInfo) {
            $appConfFields = $confField->appConfigs($appInfo['id']);
            $appConfs = array_keys($appConfFields);

            if (preg_grep('/^'.strtoupper($platform).'_.*/', $appConfs)) {
                $platformApps[$appId] = $appInfo;
            }
        }

        return $platformApps;
    }

    /**
     * Obtain list of applications supporting given platform.
     *
     * @param string $platform
     *
     * @return \Envms\FluentPDO\Query
     */
    public function getAvailbleApps($platform)
    {
        return $this->listingQuery()->where('enabled', true);
    }

    /**
     * Export Application and its Fields definiton as Json.
     *
     * @return string Json
     */
    public function getAppJson()
    {
        $appId = $this->getMyKey();
        $rawData = $this->getData();
        $export = [];

        $export['$schema'] = self::SCHEMA_URI;

        $export['image'] = $rawData['image'] ?? '';

        // Localized fields: name, description
        $localizedFields = ['name', 'description'];

        if ($appId) {
            $translations = $this->getFluentPDO()
                ->from('app_translations')
                ->where('app_id', $appId)
                ->fetchAll();
        } else {
            $translations = [];
        }

        foreach ($localizedFields as $field) {
            if (!empty($translations)) {
                $localized = [];

                foreach ($translations as $tr) {
                    if (!empty($tr[$field])) {
                        $localized[$tr['lang']] = $tr[$field];
                    }
                }

                if (\count($localized) > 0) {
                    $export[$field] = $localized;
                } else {
                    $export[$field] = $rawData[$field] ?? '';
                }
            } else {
                $export[$field] = $rawData[$field] ?? '';
            }
        }

        $export['executable'] = $rawData['executable'] ?? '';

        if (!empty($rawData['cmdparams'])) {
            $export['cmdparamsTemplate'] = $rawData['cmdparams'];
        }

        $export['homepage'] = $rawData['homepage'] ?? '';

        if (!empty($rawData['ociimage'])) {
            $export['ociimage'] = $rawData['ociimage'];
        }

        $export['uuid'] = $rawData['uuid'] ?? '';

        // Tags: stored as comma-separated in DB
        if (!empty($rawData['tags'])) {
            $export['tags'] = array_map('trim', explode(',', $rawData['tags']));
        }

        $export['version'] = $rawData['version'] ?? '';
        $export['schemaVersion'] = '3.5.0';

        // Requirements: stored as comma-separated in DB
        if (!empty($rawData['requirements'])) {
            $export['requirements'] = array_map('trim', explode(',', $rawData['requirements']));
        }

        // Environment: full structure from conffield table
        if ($appId) {
            $confField = new Conffield();
            $configFields = $confField->getAppConfigs($this);
            $environment = [];

            foreach ($configFields as $field) {
                $envEntry = [
                    'type' => $field->getType(),
                    'description' => $field->getDescription(),
                    'defval' => $field->getDefaultValue() ?? '',
                    'required' => $field->isRequired(),
                ];

                if ($field->getCategory() !== '') {
                    $envEntry['category'] = $field->getCategory();
                }

                if ($field->getOptions() !== []) {
                    $envEntry['options'] = $field->getOptions();
                }

                $environment[$field->getCode()] = $envEntry;
            }

            if (!empty($environment)) {
                $export['environment'] = $environment;
            }
        }

        // Artifacts from app_artifacts table
        if ($appId) {
            $artifactRows = $this->getFluentPDO()
                ->from('app_artifacts')
                ->where('app_id', $appId)
                ->fetchAll();

            if (!empty($artifactRows)) {
                $artifacts = [];

                foreach ($artifactRows as $row) {
                    $artifact = [
                        'name' => '',
                        'path' => $row['path'],
                        'type' => $row['type'],
                    ];

                    // Get artifact translations
                    $artTranslations = $this->getFluentPDO()
                        ->from('app_artifact_translations')
                        ->where('app_artifact_id', $row['id'])
                        ->fetchAll();

                    if (!empty($artTranslations)) {
                        $names = [];
                        $descs = [];

                        foreach ($artTranslations as $atr) {
                            if (!empty($atr['name'])) {
                                $names[$atr['lang']] = $atr['name'];
                            }

                            if (!empty($atr['description'])) {
                                $descs[$atr['lang']] = $atr['description'];
                            }
                        }

                        $artifact['name'] = \count($names) > 1 ? $names : ($names['en'] ?? reset($names) ?: '');
                        $artifact['description'] = \count($descs) > 1 ? $descs : ($descs['en'] ?? reset($descs) ?: '');
                    }

                    $artifacts[] = $artifact;
                }

                $export['artifacts'] = $artifacts;
            }
        }

        // Kubernetes: helmchart column
        if (!empty($rawData['helmchart'])) {
            $export['kubernetes'] = [
                'helm' => [
                    'chart' => $rawData['helmchart'],
                ],
            ];
        }

        if ($appId) {
            $produces = $this->getProduces();

            if (!empty($produces)) {
                $export['produces'] = $produces;
            }

            $consumes = $this->getConsumes();

            if (!empty($consumes)) {
                $export['consumes'] = $consumes;
            }

            // Exit codes from app_exit_codes table, in schema shape (localized descriptions)
            $exitCodeRows = $this->getFluentPDO()
                ->from('app_exit_codes')
                ->where('app_id', $appId)
                ->orderBy('exit_code')
                ->fetchAll();

            if (!empty($exitCodeRows)) {
                $exitCodes = [];

                foreach ($exitCodeRows as $row) {
                    $code = (string) $row['exit_code'];

                    if (!isset($exitCodes[$code])) {
                        $exitCodes[$code] = [
                            'description' => [],
                            'severity' => (string) ($row['severity'] ?? 'error'),
                            'retry' => (bool) $row['retry'],
                        ];
                    }

                    $exitCodes[$code]['description'][$row['lang']] = (string) $row['description'];
                }

                $export['exitCodes'] = $exitCodes;
            }
        }

        return json_encode($export, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES);
    }

    /**
     * valid filename for current App Json.
     *
     * @return string
     */
    public function jsonFileName()
    {
        return strtolower(trim(preg_replace('#\W+#', '_', (string) $this->getRecordName()), '_')).'.multiflexi.app.json';
    }

    /**
     * Validate JSON file against schema.
     *
     * @param string $jsonFile   Path to JSON file to validate
     * @param string $schemaFile Path to JSON schema file
     *
     * @return array<string> Array of validation errors (empty if valid)
     */
    public static function validateJson(string $jsonFile, string $schemaFile): array
    {
        $errors = [];

        if (!file_exists($jsonFile)) {
            $errors[] = "JSON file not found: {$jsonFile}";

            return $errors;
        }

        if (!file_exists($schemaFile)) {
            $errors[] = "Schema file not found: {$schemaFile}";

            return $errors;
        }

        $jsonContent = file_get_contents($jsonFile);

        if ($jsonContent === false) {
            $errors[] = "Cannot read JSON file: {$jsonFile}";

            return $errors;
        }

        $schemaContent = file_get_contents($schemaFile);

        if ($schemaContent === false) {
            $errors[] = "Cannot read schema file: {$schemaFile}";

            return $errors;
        }

        $data = json_decode($jsonContent);

        if (json_last_error() !== \JSON_ERROR_NONE) {
            $errors[] = "Invalid JSON in file {$jsonFile}: ".json_last_error_msg();

            return $errors;
        }

        $schema = json_decode($schemaContent);

        if (json_last_error() !== \JSON_ERROR_NONE) {
            $errors[] = "Invalid JSON in schema file {$schemaFile}: ".json_last_error_msg();

            return $errors;
        }

        // Validate using JSON Schema library
        $validator = new \JsonSchema\Validator();
        $validator->validate($data, $schema);

        if (!$validator->isValid()) {
            $schemaVersion = $schema->{'schemaVersion'} ?? 'unknown';
            $errors[] = sprintf(_('JSON does not comply with. %s version %s'), $schemaFile, $schemaVersion);

            foreach ($validator->getErrors() as $error) {
                $errors[] = sprintf("Property '%s': %s", $error['property'], $error['message']);
            }
        }

        return $errors;
    }

    /**
     * @return array<string> errors
     */
    public function validateAppJson(string $jsonFile): array
    {
        return self::validateJson($jsonFile, self::$appSchema);
    }

    /**
     * Remove application based on JSON file definition.
     *
     * @param string $jsonFile Path to the JSON file
     *
     * @return bool True if application was removed successfully
     */
    public function jsonAppRemove($jsonFile)
    {
        $success = true;
        $importData = json_decode(file_get_contents($jsonFile), true);

        if (\is_array($importData)) {
            $candidat = $this->listingQuery()->where('uuid', $importData['uuid']);

            if ($candidat->count()) {
                foreach ($candidat as $candidatData) {
                    $this->setMyKey($candidatData['id']);
                    $removed = $this->deleteFromSQL();

                    if (null === $removed) {
                        $success = false;
                    }

                    $this->addStatusMessage(sprintf(_('Application removal %d %s'), $candidatData['id'], $candidatData['name']), \is_int($removed) ? 'success' : 'error');
                }
            }
        }

        return $success;
    }

    /**
     * Delete application record from SQL including all related data.
     *
     * Refuses to delete while any RunTemplate still references this app — the
     * caller must remove those RunTemplates first (each carries its own job
     * history, action config, credential bindings and other cascaded data via
     * RunTemplate::deleteFromSQL(), which this method must not bypass).
     *
     * @param array|int $data
     *
     * @return null|int Number of deleted records or null on error
     *
     * @throws \RuntimeException if any RunTemplate is still assigned to this app
     */
    public function deleteFromSQL($data = null)
    {
        if (null === $data) {
            $data = $this->getData();
        }

        $appId = $this->getMyKey($data);

        $runtemplateCount = \count($this->getFluentPDO()->from('runtemplate')->where('app_id', $appId)->fetchAll());

        if ($runtemplateCount > 0) {
            throw new \RuntimeException(sprintf(
                _('Cannot delete application: %d RunTemplate(s) are still assigned. Remove them first.'),
                $runtemplateCount,
            ));
        }

        // Delete company-app associations
        $a2c = $this->getFluentPDO()->deleteFrom('companyapp')->where('app_id', $appId)->execute();

        if ($a2c !== 0) {
            $this->addStatusMessage(sprintf(_('Unassigned from %d companies'), $a2c), null === $a2c ? 'error' : 'success');
        }

        // Delete config fields
        $a2cf = $this->getFluentPDO()->deleteFrom('conffield')->where('app_id', $appId)->execute();

        if ($a2cf !== 0) {
            $this->addStatusMessage(sprintf(_('%d Config fields removed'), $a2cf), null === $a2cf ? 'error' : 'success');
        }

        // Delete configurations
        $a2cfg = $this->getFluentPDO()->deleteFrom('configuration')->where('app_id', $appId)->execute();

        if ($a2cfg !== 0) {
            $this->addStatusMessage(sprintf(_('%d Configurations removed'), $a2cfg), null === $a2cfg ? 'error' : 'success');
        }

        // Delete jobs
        $a2job = $this->getFluentPDO()->deleteFrom('job')->where('app_id', $appId)->execute();

        if ($a2job !== 0) {
            $this->addStatusMessage(sprintf(_('%d Jobs removed'), $a2job), null === $a2job ? 'error' : 'success');
        }

        // Finally delete the application itself
        return parent::deleteFromSQL($this->getMyKey($data));
    }

    /**
     * import Json App Definition file.
     *
     * @param string $jsonFile
     */
    public function importAppJson($jsonFile): array
    {
        $fields = [];
        $validationProblems = $this->validateAppJson($jsonFile);

        if ($validationProblems) {
            $this->addStatusMessage($validationProblems[0], 'debug');
            unset($validationProblems[0]);

            foreach ($validationProblems as $validationProblem) {
                $this->addStatusMessage($validationProblem, 'error');
            }
        } else {
            // Validate JSON against schema before import
            $schemaFile = self::$appSchema;

            if (!file_exists($schemaFile)) {
                throw new \RuntimeException(_('Schema file not found: ').$schemaFile);
            }

            $appSpecRaw = file_get_contents($jsonFile);

            if (empty($appSpecRaw)) {
                throw new \RuntimeException(_('App definition file is empty: ').$jsonFile);
            }

            $appSpec = json_decode($appSpecRaw, true);

            // Remove all keys starting with '$' to prevent SQL errors
            foreach (array_keys($appSpec) as $key) {
                if (str_starts_with($key, '$')) {
                    unset($appSpec[$key]);
                }
            }

            // Also remove any other known non-database keys
            // produces and consumes are imported separately below

            if (json_last_error() !== \JSON_ERROR_NONE) {
                throw new \RuntimeException(_('Invalid JSON: ').json_last_error_msg());
            }

            // Extract localized fields
            $localizedFields = ['name', 'title', 'description'];
            $defaultLang = 'en'; // Default language
            $translations = [];

            foreach ($localizedFields as $field) {
                if (isset($appSpec[$field])) {
                    if (\is_string($appSpec[$field])) {
                        // Legacy string format
                        $fields[$field] = $appSpec[$field];
                    } elseif (\is_array($appSpec[$field])) {
                        // Localized object format
                        $fields[$field] = $appSpec[$field][$defaultLang] ?? reset($appSpec[$field]);

                        foreach ($appSpec[$field] as $lang => $value) {
                            $translations[$lang][$field] = $value;
                        }
                    }
                }
            }

            // Extract non-localized fields
            $nonLocalizedFields = ['executable', 'setup', 'cmdparams', 'deploy', 'homepage', 'requirements',
                'ociimage', 'version', 'code', 'uuid', 'tags', 'resultfile'];

            foreach ($nonLocalizedFields as $field) {
                if (isset($appSpec[$field])) {
                    $fields[$field] = $appSpec[$field];
                }
            }

            // The schema names this key "cmdparamsTemplate" (as exportAppJson() writes it);
            // the database column is "cmdparams". The legacy "cmdparams" key still wins.
            if (isset($appSpec['cmdparamsTemplate']) && !isset($fields['cmdparams'])) {
                $fields['cmdparams'] = $appSpec['cmdparamsTemplate'];
            }

            if (isset($appSpec['topics'])) { // Backward compatibility for old specs
                $fields['tags'] = $appSpec['topics'];
            }

            // Set defaults for required fields if not present
            if (!isset($fields['deploy'])) {
                $fields['deploy'] = ''; // Empty string as default
            }

            if (!isset($fields['homepage'])) {
                $fields['homepage'] = ''; // Empty string as default
            }

            // Handle requirements field (convert array to comma-separated string if needed)
            if (isset($fields['requirements'])) {
                if (\is_array($fields['requirements'])) {
                    $fields['requirements'] = implode(',', array_filter($fields['requirements']));
                }
            } else {
                $fields['requirements'] = ''; // Empty string as default
            }

            // Handle tags field (convert array to comma-separated string if needed)
            if (isset($fields['tags'])) {
                if (\is_array($fields['tags'])) {
                    $fields['tags'] = implode(',', array_filter($fields['tags']));
                }
            } else {
                $fields['tags'] = ''; // Empty string as default
            }

            // Handle artifacts field (convert array to string if needed)
            if (isset($appSpec['artifacts'])) {
                if (\is_array($appSpec['artifacts'])) {
                    // Convert artifacts array to a pattern string
                    $patterns = [];

                    foreach ($appSpec['artifacts'] as $artifact) {
                        if (isset($artifact['path'])) {
                            $patterns[] = $artifact['path'];
                        }
                    }

                    $fields['artifacts'] = implode(',', $patterns);
                } else {
                    $fields['artifacts'] = $appSpec['artifacts'];
                }
            }

            // Extract helmchart from kubernetes.helm.chart if present
            if (!empty($appSpec['kubernetes']['helm']['chart'])) {
                $fields['helmchart'] = $appSpec['kubernetes']['helm']['chart'];
            }

            // Handle environment configurations
            if (isset($appSpec['environment']) && \is_array($appSpec['environment'])) {
                // We'll handle environment import after saving the app
                $environmentConfigs = $appSpec['environment'];
            }

            // Handle environment artifacts
            if (isset($appSpec['artifacts']) && \is_array($appSpec['artifacts'])) {
                // We'll handle environment import after saving the app
                $artifacts = $appSpec['artifacts'];
            }

            // Check if app already exists by UUID first, then by name as fallback
            $existingApp = null;

            if (isset($fields['uuid'])) {
                $existingApp = $this->getFluentPDO()
                    ->from('apps')
                    ->where('uuid', $fields['uuid'])
                    ->fetch();
            }

            if (!$existingApp && isset($fields['name'])) {
                $existingApp = $this->getFluentPDO()
                    ->from('apps')
                    ->where('name', $fields['name'])
                    ->fetch();
            }

            if ($existingApp) {
                // Update existing app
                $appId = $existingApp['id'];
                $this->setMyKey($appId);

                // Heal applications imported before codes were generated
                if (empty($fields['code']) && empty($existingApp['code'])) {
                    $fields['code'] = $this->uniqueCode($fields + $existingApp);
                }

                $this->takeData($fields);
                $this->saveToSQL();
            } else {
                // Create new app
                $this->takeData($fields);
                $appId = $this->saveToSQL();
            }

            // Save translations to app_translations table
            foreach ($translations as $lang => $data) {
                // Check if translation already exists
                $existingTranslation = $this->getFluentPDO()
                    ->from('app_translations')
                    ->where('app_id', $appId)
                    ->where('lang', $lang)
                    ->fetch();

                if ($existingTranslation) {
                    // Update existing translation
                    $this->getFluentPDO()
                        ->update('app_translations')
                        ->set($data)
                        ->where('app_id', $appId)
                        ->where('lang', $lang)
                        ->execute();
                } else {
                    // Insert new translation
                    $this->getFluentPDO()
                        ->insertInto('app_translations', array_merge($data, [
                            'app_id' => $appId,
                            'lang' => $lang,
                        ]))
                        ->execute();
                }
            }

            // Import environment configurations if present
            if (isset($environmentConfigs)) {
                $this->importEnvironmentConfigs($appId, $environmentConfigs);
            }

            if (isset($artifacts)) {
                $this->importDefinedArtifacts($appId, $artifacts);
            }

            // Import exit codes if present
            if (isset($appSpec['exitCodes']) && \is_array($appSpec['exitCodes'])) {
                $this->importExitCodes($appId, $appSpec['exitCodes']);
            }

            if (isset($appSpec['produces']) && \is_array($appSpec['produces'])) {
                $this->importProduces($appId, $appSpec['produces']);
            }

            if (isset($appSpec['consumes']) && \is_array($appSpec['consumes'])) {
                $this->importConsumes($appId, $appSpec['consumes']);
            }
        }

        return $fields;
    }

    /**
     * Get localized data value for a given key.
     */
    public function getLocalizedDataValue(string $key): ?string
    {
        $localizedData = $this->getDataValue('localized');

        return $localizedData[$key] ?? $this->getDataValue($key);
    }

    /**
     * Check if all required environment fields have values.
     *
     * @param array $keysValues Additional key/value pairs to consider
     * @param bool  $verbose    Whether to add status messages
     *
     * @return bool True if all required fields have values
     */
    public function checkRequiredFields(array $keysValues = [], bool $verbose = false): bool
    {
        $ok = true;

        $confField = new Conffield();
        $appEnvironmentFields = $confField->getAppConfigs($this);

        foreach ($appEnvironmentFields as $fieldName => $field) {
            $submitted = \array_key_exists($fieldName, $keysValues) ? $keysValues[$fieldName] : $field->getValue();

            if ($field->isRequired() && empty($submitted)) {
                if ($verbose) {
                    $this->addStatusMessage(sprintf(_('The required configuration key `%s` was not filled'), $fieldName), 'warning');
                }

                $ok = false;
            }
        }

        return $ok;
    }

    /**
     * Application Requirements as Array.
     *
     * @return array<string>
     */
    public function getRequirements(): array
    {
        $reqs = (string) $this->getDataValue('requirements');

        return \strlen($reqs) ? (strstr($reqs, ',') ? explode(',', $reqs) : [$reqs]) : [];
    }

    /**
     * Load application image from file.
     *
     * @param string $uuid   Application UUID
     * @param string $prefix Path prefix where to look for the image
     *
     * @return bool Success
     */
    public function loadImage($uuid, $prefix): bool
    {
        $imageFile = $prefix.$this->getDataValue('uuid').'.svg';

        if (file_exists($imageFile)) {
            $this->setDataValue('image', 'data:image/svg+xml;base64,'.base64_encode(file_get_contents($imageFile)));
            $result = true;
        } else {
            $result = false;
        }

        return $result;
    }

    /**
     * Get application configuration fields.
     */
    public function getEnvironment(): ConfigFields
    {
        $confField = new Conffield();

        return $confField->getAppConfigs($this);
    }

    /**
     * Currently used UI language code (e.g. 'en', 'cs').
     */
    public static function currentLang(): string
    {
        return substr(\Ease\Locale::$localeUsed ?? 'en_US', 0, 2);
    }

    /**
     * Get localized description of an exit code defined by this application.
     *
     * Falls back to English when the requested language has no translation,
     * then to the generic sysexits meaning (Symfony Process), then to 'Undocumented'.
     *
     * @param int         $exitCode Exit code number
     * @param null|string $lang     Language code; null = current UI locale
     */
    public function exitCodeDescription(int $exitCode, ?string $lang = null): string
    {
        $lang ??= self::currentLang();
        $description = $this->fetchExitCodeValue($exitCode, $lang, 'description');

        if ($description === null && $lang !== 'en') {
            $description = $this->fetchExitCodeValue($exitCode, 'en', 'description');
        }

        if ($description === null && class_exists(\Symfony\Component\Process\Process::class)) {
            $description = \Symfony\Component\Process\Process::$exitCodes[$exitCode] ?? null;
        }

        return $description ?? _('Undocumented');
    }

    /**
     * Whether this application documents the given exit code (in any stored language).
     *
     * @param int         $exitCode Exit code number
     * @param null|string $lang     Language code; null = current UI locale (English is always accepted)
     */
    public function hasExitCode(int $exitCode, ?string $lang = null): bool
    {
        $lang ??= self::currentLang();

        return $this->fetchExitCodeValue($exitCode, $lang, 'description') !== null
            || $this->fetchExitCodeValue($exitCode, 'en', 'description') !== null;
    }

    /**
     * Get all exit code definitions of this application, keyed by exit code.
     *
     * @param null|string $lang Language code; null = current UI locale, fallback to English
     *
     * @return array<int, array{description: string, severity: string, retry: bool}>
     */
    public function getExitCodes(?string $lang = null): array
    {
        $lang ??= self::currentLang();
        $rows = $this->getFluentPDO()->from('app_exit_codes')
            ->where('app_id', $this->getMyKey())
            ->orderBy('exit_code')
            ->fetchAll();

        $byCode = [];

        foreach ($rows as $row) {
            $byCode[(int) $row['exit_code']][$row['lang']] = $row;
        }

        $result = [];

        foreach ($byCode as $code => $langs) {
            $row = $langs[$lang] ?? $langs['en'] ?? reset($langs);
            $result[$code] = [
                'description' => (string) $row['description'],
                'severity' => (string) ($row['severity'] ?? 'error'),
                'retry' => (bool) $row['retry'],
            ];
        }

        ksort($result);

        return $result;
    }

    /**
     * Fetch a single column of an exit code row.
     *
     * @return null|string null when no matching row exists
     */
    protected function fetchExitCodeValue(int $exitCode, string $lang, string $column): ?string
    {
        $row = $this->getFluentPDO()->from('app_exit_codes')
            ->select([$column])
            ->where(['app_id' => $this->getMyKey(), 'exit_code' => $exitCode, 'lang' => $lang])
            ->fetch();

        return $row ? (string) $row[$column] : null;
    }

    /**
     * Get all output files produced by this application.
     *
     * Collects files from two sources:
     * 1. Legacy RESULT_FILE environment variable (backward compatibility)
     * 2. Artifact definitions from app_artifacts table (pattern-matched in temp dir)
     *
     * @param null|ConfigFields $jobEnvironment Job's resolved runtime environment (with macros
     *                                          already substituted). When omitted, falls back to
     *                                          the app's static config defaults, which still
     *                                          contain unresolved macros such as `{ACCOUNT_NUMBER}`.
     *
     * @return array<string> List of existing file paths
     */
    public function getResultFiles(?ConfigFields $jobEnvironment = null): array
    {
        $resultFiles = [];
        $appId = $this->getMyKey();

        if (!$appId) {
            return $resultFiles;
        }

        $tmpDir = Defaults::$MULTIFLEXI_TMP;

        // Legacy: RESULT_FILE environment variable
        $cfgField = ($jobEnvironment ?? $this->getEnvironment())->getFieldByCode('RESULT_FILE');

        if ($cfgField && !empty($cfgField->getValue())) {
            $resultFiles[] = Job::tmpfilepath($cfgField->getValue());
        }

        // Artifact definitions from app manifest (app_artifacts table)
        if ($appId) {
            $artifactDefs = $this->getFluentPDO()
                ->from('app_artifacts')
                ->where('app_id', $appId)
                ->fetchAll();

            foreach ($artifactDefs as $artifactDef) {
                $pattern = $artifactDef['path'];

                if (empty($pattern)) {
                    continue;
                }

                // Scan temp directory for files matching the artifact path pattern
                $files = @scandir($tmpDir);

                if ($files === false) {
                    continue;
                }

                foreach ($files as $file) {
                    if ($file === '.' || $file === '..') {
                        continue;
                    }

                    $fullPath = $tmpDir.\DIRECTORY_SEPARATOR.$file;

                    if (!is_file($fullPath)) {
                        continue;
                    }

                    // Match against artifact path pattern (regex)
                    if (@preg_match('/'.$pattern.'/', $file) === 1) {
                        // Avoid duplicates
                        if (!\in_array($fullPath, $resultFiles, true)) {
                            $resultFiles[] = $fullPath;
                        }
                    }
                }
            }
        }

        return $resultFiles;
    }

    /**
     * Import artifact definitions from app JSON.
     */
    protected function importDefinedArtifacts(int $appId, array $artifactDefs): void
    {
        $defaultLang = 'en';

        // Delete existing artifact definitions for this app to ensure clean import
        $this->getFluentPDO()
            ->deleteFrom('app_artifacts')
            ->where('app_id', $appId)
            ->execute();

        foreach ($artifactDefs as $artifactDef) {
            $artifactRecord = [
                'app_id' => $appId,
                'path' => $artifactDef['path'] ?? '',
                'type' => $artifactDef['type'] ?? 'file',
            ];

            $artifactId = $this->getFluentPDO()
                ->insertInto('app_artifacts', $artifactRecord)
                ->execute();

            if (!$artifactId) {
                $this->addStatusMessage(sprintf(_('Failed to insert artifact definition: %s'), $artifactDef['path'] ?? ''), 'warning');

                continue;
            }

            // Collect localized strings for name and description
            $translations = [];

            // Handle localized name
            if (isset($artifactDef['name'])) {
                if (\is_string($artifactDef['name'])) {
                    $translations[$defaultLang]['name'] = $artifactDef['name'];
                } elseif (\is_array($artifactDef['name'])) {
                    foreach ($artifactDef['name'] as $lang => $value) {
                        $translations[$lang]['name'] = $value;
                    }
                }
            }

            // Handle localized description
            if (isset($artifactDef['description'])) {
                if (\is_string($artifactDef['description'])) {
                    $translations[$defaultLang]['description'] = $artifactDef['description'];
                } elseif (\is_array($artifactDef['description'])) {
                    foreach ($artifactDef['description'] as $lang => $value) {
                        $translations[$lang]['description'] = $value;
                    }
                }
            }

            // Insert translations
            foreach ($translations as $lang => $data) {
                $this->getFluentPDO()
                    ->insertInto('app_artifact_translations', array_merge($data, [
                        'app_artifact_id' => $artifactId,
                        'lang' => $lang,
                    ]))
                    ->execute();
            }
        }
    }

    /**
     * Import environment configurations from app JSON.
     */
    protected function importEnvironmentConfigs(int $appId, array $environmentConfigs): void
    {
        $defaultLang = 'en';

        // First, delete existing environment configurations for this app to ensure clean import
        $this->getFluentPDO()
            ->deleteFrom('conffield')
            ->where('app_id', $appId)
            ->execute();

        foreach ($environmentConfigs as $key => $config) {
            // Prepare data for conffield table
            $configData = [
                'app_id' => $appId,
                'keyname' => $key,
                'type' => $config['type'] ?? 'string',
                'category' => self::normalizeCategory($config['category'] ?? ''),
                'defval' => $this->convertDefval($config['defval'] ?? '', $config['type'] ?? 'string'),
                'required' => isset($config['required']) ? (int) $config['required'] : 0,
            ];

            // Allowed values of a "set" field (value => label, or a plain list of values)
            if (!empty($config['options']) && \is_array($config['options'])) {
                $configData['options'] = json_encode($config['options'], \JSON_UNESCAPED_UNICODE);
            }

            // Handle localized description field
            if (isset($config['description'])) {
                if (\is_string($config['description'])) {
                    // Legacy string format
                    $configData['description'] = $config['description'];
                } elseif (\is_array($config['description'])) {
                    // Localized object format - use default language for main table
                    $configData['description'] = $config['description'][$defaultLang] ?? reset($config['description']);
                }
            } else {
                $configData['description'] = '';
            }

            // Insert configuration field definition
            try {
                $configId = $this->getFluentPDO()
                    ->insertInto('conffield', $configData)
                    ->execute();
            } catch (\Throwable $exception) {
                if (!\array_key_exists('options', $configData)) {
                    throw $exception;
                }

                // The database may not have the conffield.options column yet (the
                // multiflexi-database migration did not run before this import).
                // Store the field without its allowed values; they are filled in by
                // the next import once the schema is migrated.
                unset($configData['options']);
                $this->addStatusMessage(sprintf(_('Allowed values of %s not stored (conffield.options is missing, run database migration)'), $key), 'warning');

                $configId = $this->getFluentPDO()
                    ->insertInto('conffield', $configData)
                    ->execute();
            }

            // TODO: Save localized descriptions when conffield_translations table is created
            // For now, we're using the default language description in the main table
        }
    }

    /**
     * Normalize a configuration option category against the schema enum.
     *
     * @param string $category Raw category from the application definition
     *
     * @return string One of API|Database|Behavior|Security|Other, or '' when unset/invalid
     */
    protected static function normalizeCategory(string $category): string
    {
        $allowed = ['API', 'Database', 'Behavior', 'Security', 'Other'];

        return \in_array($category, $allowed, true) ? $category : '';
    }

    /**
     * Import exit codes from app JSON.
     *
     * @param int   $appId     Application ID
     * @param array $exitCodes Exit codes definitions from JSON
     */
    protected function importExitCodes(int $appId, array $exitCodes): void
    {
        // First, delete existing exit codes for this app to ensure clean import
        $this->getFluentPDO()
            ->deleteFrom('app_exit_codes')
            ->where('app_id', $appId)
            ->execute();

        foreach ($exitCodes as $exitCode => $codeData) {
            // Cast exit code to integer
            $exitCodeInt = (int) $exitCode;

            // Extract severity and retry settings (not localized)
            $severity = $codeData['severity'] ?? 'error';
            $retry = isset($codeData['retry']) ? (bool) $codeData['retry'] : false;

            // Handle localized description field
            $descriptions = [];

            if (isset($codeData['description'])) {
                if (\is_string($codeData['description'])) {
                    // Legacy string format - assume English
                    $descriptions['en'] = $codeData['description'];
                } elseif (\is_array($codeData['description'])) {
                    // Localized object format
                    $descriptions = $codeData['description'];
                }
            }

            // Insert exit code records for each language
            foreach ($descriptions as $lang => $description) {
                $this->getFluentPDO()
                    ->insertInto('app_exit_codes', [
                        'app_id' => $appId,
                        'exit_code' => $exitCodeInt,
                        'lang' => $lang,
                        'description' => $description,
                        'severity' => $severity,
                        'retry' => $retry ? 1 : 0,
                    ])
                    ->execute();
            }
        }
    }


    /**
     * Import produces definitions from app JSON.
     */
    protected function importProduces(int $appId, array $producesDefs): void
    {
        $this->getFluentPDO()
            ->deleteFrom('app_produces')
            ->where('app_id', $appId)
            ->execute();

        foreach ($producesDefs as $name => $def) {
            $this->getFluentPDO()
                ->insertInto('app_produces', [
                    'app_id' => $appId,
                    'name' => $name,
                    'format' => $def['format'] ?? 'json',
                    'description_json' => isset($def['description']) ? json_encode($def['description']) : null,
                    'patterns_json' => isset($def['patterns']) ? json_encode($def['patterns']) : null,
                    'fields_json' => isset($def['fields']) ? json_encode($def['fields']) : null,
                ])
                ->execute();
        }
    }

    /**
     * Import consumes definitions from app JSON.
     */
    protected function importConsumes(int $appId, array $consumesDefs): void
    {
        $this->getFluentPDO()
            ->deleteFrom('app_consumes')
            ->where('app_id', $appId)
            ->execute();

        foreach ($consumesDefs as $name => $def) {
            $this->getFluentPDO()
                ->insertInto('app_consumes', [
                    'app_id' => $appId,
                    'name' => $name,
                    'format' => $def['format'] ?? 'json',
                    'description_json' => isset($def['description']) ? json_encode($def['description']) : null,
                    'required' => isset($def['required']) ? (int) $def['required'] : 1,
                    'target_env_key' => $def['target'] ?? null,
                    'fields_json' => isset($def['fields']) ? json_encode($def['fields']) : null,
                ])
                ->execute();
        }
    }

    /**
     * Return the app's produces definitions as an array suitable for JSON export.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getProduces(): array
    {
        $appId = $this->getMyKey();

        if (!$appId) {
            return [];
        }

        $rows = $this->getFluentPDO()
            ->from('app_produces')
            ->where('app_id', $appId)
            ->fetchAll();

        $result = [];

        foreach ($rows as $row) {
            $entry = ['format' => $row['format']];

            if (!empty($row['description_json'])) {
                $entry['description'] = json_decode($row['description_json'], true);
            }

            if (!empty($row['patterns_json'])) {
                $entry['patterns'] = json_decode($row['patterns_json'], true);
            }

            if (!empty($row['fields_json'])) {
                $entry['fields'] = json_decode($row['fields_json'], true);
            }

            $result[$row['name']] = $entry;
        }

        return $result;
    }

    /**
     * Return the app's consumes definitions as an array suitable for JSON export.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getConsumes(): array
    {
        $appId = $this->getMyKey();

        if (!$appId) {
            return [];
        }

        $rows = $this->getFluentPDO()
            ->from('app_consumes')
            ->where('app_id', $appId)
            ->fetchAll();

        $result = [];

        foreach ($rows as $row) {
            $entry = [
                'format' => $row['format'],
                'required' => (bool) $row['required'],
            ];

            if (!empty($row['description_json'])) {
                $entry['description'] = json_decode($row['description_json'], true);
            }

            if (!empty($row['target_env_key'])) {
                $entry['target'] = $row['target_env_key'];
            }

            if (!empty($row['fields_json'])) {
                $entry['fields'] = json_decode($row['fields_json'], true);
            }

            $result[$row['name']] = $entry;
        }

        return $result;
    }
    /**
     * Convert default value based on type.
     *
     * @param mixed $defval
     */
    protected function convertDefval($defval, string $type): string
    {
        if (\is_array($defval)) {
            return implode(',', array_map('strval', $defval));
        }

        switch ($type) {
            case 'bool':
            case 'boolean':
                return $defval === true || $defval === 'true' || $defval === 1 || $defval === '1' ? '1' : '0';
            case 'int':
            case 'integer':
                return (string) (int) $defval;
            case 'float':
            case 'double':
                return (string) (float) $defval;

            default:
                return (string) $defval;
        }
    }
}
