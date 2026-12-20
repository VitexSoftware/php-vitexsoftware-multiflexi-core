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
 * MultiFlexi - Company Management Class.
 *
 * @author Vítězslav Dvořák <info@vitexsoftware.cz>
 * @copyright  2018-2026 VitexSoftware
 */
class Company extends DBEngine
{
    public ?string $keyword = 'company';
    public ?string $createColumn = null;
    public int $abraflexiId;

    public function __construct($identifier = null, $options = [])
    {
        $this->myTable = 'company';
        $this->nameColumn = 'name';
        $this->createColumn = 'DatCreate';
        $this->lastModifiedColumn = 'DatUpdate';
        parent::__construct($identifier, $options);
    }

    public function __destruct()
    {
        $this->pdo = null;
    }

    public function __sleep(): array
    {
        $this->pdo = null;

        return ['data', 'objectName', 'myTable', 'nameColumn', 'createColumn', 'lastModifiedColumn'];
    }

    /**
     * Insert the company. A new company is enabled unless stated otherwise.
     *
     * @param null|array<string, mixed> $data
     */
    #[\Override]
    public function insertToSQL($data = null)
    {
        if (null === $data) {
            $data = $this->getData();
        }

        if (!isset($data['enabled'])) {
            $data['enabled'] = 1;
            $this->setDataValue('enabled', 1);
        }

        return parent::insertToSQL($data);
    }

    /**
     * Prepare data for save.
     */
    #[\Override]
    public function takeData(array $data): int
    {
        // Absent "enabled" means "not given": keep the stored state
        if (\array_key_exists('enabled', $data)) {
            $data['enabled'] = (int) filter_var($data['enabled'], \FILTER_VALIDATE_BOOLEAN);
        }

        if (\array_key_exists('slug', $data) && empty($data['slug'])) {
            unset($data['slug']);
        }

        if (\array_key_exists('customer', $data) && empty($data['customer'])) {
            unset($data['customer']);
        }

        unset($data['class']);

        if (!\array_key_exists('logo', $data) && \array_key_exists('imageraw', $_FILES) && !empty($_FILES['imageraw']['name'])) {
            $uploadfile = sys_get_temp_dir().'/'.basename($_FILES['imageraw']['name']);

            if (move_uploaded_file($_FILES['imageraw']['tmp_name'], $uploadfile)) {
                $data['logo'] = 'data:'.mime_content_type($uploadfile).';base64,'.base64_encode(file_get_contents($uploadfile));
                unlink($uploadfile);
                unset($data['imageraw']);
            }
        }

        if (\array_key_exists('logo', $data) && !self::isValidLogo(\is_string($data['logo']) ? $data['logo'] : null)) {
            $data['logo'] = null;
        }

        //            if(empty($this->getDataValue('logo'))){
        //                $data['logo'] = 'data:image/svg+xml;base64,' . base64_encode(\AbraFlexi\ui\CompanyLogo::$none);
        //            }

        return parent::takeData($data);
    }

    /**
     * Is the value usable as an image source (<img src>)?
     *
     * Accepts data:image/...;base64 URIs, http(s) URLs and relative image paths.
     * Rejects empty values and garbage such as a literal quote pair ('').
     */
    public static function isValidLogo(?string $logo): bool
    {
        if ($logo === null || trim($logo) === '') {
            return false;
        }

        $logo = trim($logo);

        if (preg_match('#^data:image/[a-z0-9.+-]+;base64,[A-Za-z0-9+/=\s]+$#i', $logo) === 1) {
            return true;
        }

        if (preg_match('#^https?://[^\s\'"]+$#i', $logo) === 1) {
            return true;
        }

        return preg_match('#^[A-Za-z0-9_./-]+\.(?:svg|png|jpe?g|gif|webp|ico)$#i', $logo) === 1;
    }

    /**
     * Logo suitable for <img src>, or null when none is set or the stored value is invalid.
     */
    public function getLogoUrl(): ?string
    {
        $logo = $this->getDataValue('logo');

        return self::isValidLogo(\is_string($logo) ? $logo : null) ? trim($logo) : null;
    }

    /**
     * Get Current record name.
     *
     * @return string
     */
    public function getRecordName()
    {
        return $this->getDataValue('name');
    }

    /**
     * Link to record's page.
     *
     * @return string
     */
    public function getLink()
    {
        return $this->keyword.'.php?id='.$this->getMyKey();
    }

    /**
     * Company Environment.
     */
    public function getEnvironment(): ConfigFields
    {
        return new CompanyEnv($this);
    }
}
