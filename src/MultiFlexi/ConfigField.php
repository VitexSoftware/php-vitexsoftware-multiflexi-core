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
 * Description of ConfigField.
 *
 * @author Vitex <info@vitexsoftware.cz>
 */
class ConfigField
{
    private string $code;
    private string $name;
    private string $description;
    private string $hint;
    private string $source = '';
    private string $note = '';
    private ?string $value;
    private string $type;
    private string $category = '';
    private ?string $defaultValue = null;
    private bool $required = false;
    private bool $isSecret = false; // New property to mark sensitive content
    private bool $isSealed = false; // Value is stored encrypted (see Security\JobEnvironmentStore)
    private bool $isManual = true;
    private bool $multiLine = false;
    private ?string $logo = null; // Add logo property
    private bool $isExpiring = false; // New property to mark expiring fields

    /**
     * Allowed values of a field of type "set" (value => label).
     *
     * @var array<string, string>
     */
    private array $options = [];

    /** @var array<string, array<string, string>|string> */
    private array $optionDescriptions = [];

    /**
     * ConfigField constructor.
     *
     * @param string $code        Field code
     * @param string $type        Field type
     * @param string $name        Field name
     * @param string $description Field description
     * @param string $hint        Field hint
     * @param string $value       Field value
     */
    public function __construct(string $code, string $type, string $name = '', string $description = '', string $hint = '', ?string $value = null)
    {
        $this->setCode($code);
        $this->setType($type);
        $this->setName(empty($name) ? $code : $name);
        $this->setDescription($description);
        $this->setHint($hint);
        $this->setValue($value);
    }

    /**
     * Set name of the field.
     */
    public function setName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    /**
     * Summary of getName.
     */
    public function getName(): string
    {
        return $this->name;
    }
    public function setDescription(string $description): self
    {
        $this->description = $description;

        return $this;
    }

    /**
     * Get Field description.
     */
    public function getDescription(): string
    {
        return $this->description;
    }

    /**
     * Set Hint for Field.
     */
    public function setHint(string $hint): self
    {
        $this->hint = $hint;

        return $this;
    }
    public function getHint(): string
    {
        return $this->hint;
    }
    public function setValue(?string $value): self
    {
        $this->value = $value;

        return $this;
    }

    public function getValue(): ?string
    {
        return null === $this->value && null !== $this->getDefaultValue() ? $this->getDefaultValue() : $this->value;
    }

    public function setCode(string $code): self
    {
        $this->code = $code;

        return $this;
    }

    /**
     * Column Key.
     */
    public function getCode(): string
    {
        return $this->code;
    }

    public function setSource(string $source): self
    {
        $this->source = $source;

        return $this;
    }
    public function getSource(): string
    {
        return $this->source;
    }
    public function setNote(string $note): self
    {
        $this->note = $note;

        return $this;
    }
    public function getNote(): string
    {
        return $this->note;
    }

    /**
     * Recognized config fields types.
     *
     * @param string $type one of 'string', 'file-path', 'email', 'url', 'integer', 'float', 'bool'
     *
     * @throws \InvalidArgumentException
     */
    public function setType(string $type): self
    {
        $allowedTypes = ['string', 'file-path', 'email', 'url', 'integer', 'float', 'bool', 'password', 'secret', 'set', 'multiset', 'text'];

        if (!\in_array($type, $allowedTypes, true)) {
            throw new \InvalidArgumentException("Invalid type: {$type}. Allowed types are: ".implode(', ', $allowedTypes));
        }

        $this->type = $type;

        if ($type === 'password' || $type === 'secret') {
            $this->setSecret(true);
        }

        return $this->setMultiLine($type === 'text');
    }
    public function getType(): string
    {
        return $this->type;
    }

    /**
     * Configuration option category as defined by the application schema.
     *
     * @param string $category one of 'API', 'Database', 'Behavior', 'Security', 'Other' (empty = unset)
     */
    public function setCategory(string $category): self
    {
        $this->category = $category;

        return $this;
    }

    /**
     * Group/category this option belongs to (empty string when not set).
     */
    public function getCategory(): string
    {
        return $this->category;
    }

    public function setDefaultValue(?string $defaultValue): self
    {
        $this->defaultValue = $defaultValue;

        return $this;
    }

    /**
     * Optional default value.
     */
    public function getDefaultValue(): ?string
    {
        return $this->defaultValue;
    }

    public function setRequired(bool $required): self
    {
        $this->required = $required;

        return $this;
    }

    public function isRequired(): bool
    {
        return $this->required;
    }

    /**
     * Set whether the field contains sensitive content.
     */
    public function setSecret(bool $isSecret): self
    {
        $this->isSecret = $isSecret;

        return $this;
    }

    /**
     * Check if the field contains sensitive content.
     */
    public function isSecret(): bool
    {
        return $this->isSecret;
    }

    /**
     * Mark the value as encrypted; stored copies only, never used for execution.
     */
    public function setSealed(bool $isSealed): self
    {
        $this->isSealed = $isSealed;

        return $this;
    }

    public function isSealed(): bool
    {
        return $this->isSealed;
    }

    /**
     * Fixed-length placeholder shown instead of a set secret value.
     *
     * Fixed length is deliberate: a mask derived from the real value's
     * length would itself leak information about the secret.
     */
    public const MASKED_SET = '••••••••';

    /**
     * Placeholder shown instead of an empty/unset secret value.
     */
    public const MASKED_EMPTY = '(not set)';

    /**
     * Whether this field's value must never be shown in plaintext to
     * external consumers (UI, API, CLI output).
     */
    public function isRedactable(): bool
    {
        return $this->isSecret() || \in_array($this->getType(), ['password', 'secret'], true);
    }

    /**
     * Turn a raw value into its display-safe masked form.
     */
    public static function maskValue(?string $value): string
    {
        return ($value === null || $value === '') ? self::MASKED_EMPTY : self::MASKED_SET;
    }

    /**
     * Value safe to expose to UI/API/CLI: masked when isRedactable(), raw otherwise.
     */
    public function getDisplayValue(): string
    {
        return $this->isRedactable() ? self::maskValue($this->getValue()) : (string) $this->getValue();
    }

    /**
     * Canonical truthiness check for a bool-typed ConfigField's stored/raw
     * string value. Accepts the DB convention ('true'/'false') plus common
     * truthy strings ('1', 'yes', 'on'), case-insensitive, so every UI form
     * that renders a bool ConfigField agrees on one rule.
     */
    public static function isTruthy(?string $value): bool
    {
        return \in_array(strtolower((string) $value), ['true', '1', 'yes', 'on'], true);
    }

    /**
     * Whether this field's own current value (falling back to its default,
     * per getValue()) is truthy.
     */
    public function isCurrentlyTrue(): bool
    {
        return self::isTruthy($this->getValue());
    }

    /**
     * Set whether the field value is populated manually.
     */
    public function setManual(bool $isManual): self
    {
        $this->isManual = $isManual;

        return $this;
    }

    /**
     * Is the field populated manually ?
     */
    public function isManual(): bool
    {
        return $this->isManual;
    }

    /**
     * Set whether the field should use a textarea (multi-line input).
     */
    public function setMultiLine(bool $multiLine): self
    {
        $this->multiLine = $multiLine;

        return $this;
    }

    /**
     * Check if the field should use a textarea (multi-line input).
     */
    public function isMultiLine(): bool
    {
        return $this->multiLine;
    }

    /**
     * Set logo (unicode emoticon or image file name).
     */
    public function setLogo(?string $logo): self
    {
        $this->logo = $logo;

        return $this;
    }

    /**
     * Get logo (unicode emoticon or image file name).
     */
    public function getLogo(): ?string
    {
        return $this->logo;
    }

    /**
     * Set whether the field is expiring (e.g., token or credential with expiration).
     */
    public function setExpiring(bool $isExpiring): self
    {
        $this->isExpiring = $isExpiring;

        return $this;
    }

    /**
     * Check if the field is expiring.
     */
    public function isExpiring(): bool
    {
        return $this->isExpiring;
    }

    /**
     * Set allowed values of the field (types "set" and "multiset").
     *
     * Accepted shapes: list of values; value => label map; list of
     * {value, label, description?} objects. A label may be a string or a
     * language => string map.
     *
     * @param array<int|string, mixed> $options
     */
    public function setOptions(array $options): self
    {
        $normalized = [];
        $descriptions = [];

        foreach ($options as $value => $label) {
            if (\is_array($label) && isset($label['value'])) {
                $key = (string) $label['value'];
                $normalized[$key] = $label['label'] ?? $key;

                if (isset($label['description'])) {
                    $descriptions[$key] = $label['description'];
                }
            } elseif (\is_int($value)) {
                $normalized[(string) $label] = (string) $label;
            } else {
                $normalized[(string) $value] = \is_array($label) ? $label : (string) $label;
            }
        }

        $this->options = $normalized;
        $this->optionDescriptions = $descriptions;

        return $this;
    }

    /**
     * Get allowed values of the field.
     *
     * @return array<string, array<string, string>|string> value => label (string or language map)
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * Localized label of an option; falls back to en, then first available, then the value.
     */
    public function getOptionLabel(string $value, ?string $lang = null): string
    {
        return self::pickLocalized($this->options[$value] ?? $value, $lang) ?: $value;
    }

    /**
     * Localized description of an option, empty string when none.
     */
    public function getOptionDescription(string $value, ?string $lang = null): string
    {
        return self::pickLocalized($this->optionDescriptions[$value] ?? '', $lang);
    }

    public function isMultiValue(): bool
    {
        return $this->type === 'multiset';
    }

    /**
     * Selected values of a multiset field (CSV or array) as a list.
     *
     * @param array<int, string>|string $value
     *
     * @return array<int, string>
     */
    public static function splitValues($value): array
    {
        $list = \is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_filter(array_map('trim', array_map('strval', $list)), static fn (string $v): bool => $v !== ''));
    }

    /**
     * @param array<string, string>|string $text
     */
    private static function pickLocalized($text, ?string $lang): string
    {
        if (!\is_array($text)) {
            return (string) $text;
        }

        $lang = $lang ? strtolower(substr($lang, 0, 2)) : null;

        return (string) ($text[$lang] ?? $text['en'] ?? reset($text) ?: '');
    }

    /**
     * Get the configuration field as an array.
     *
     * @return array<string, array<string, string>|bool|string>
     */
    public function getArray(): array
    {
        return [
            'keyname' => $this->getCode(),
            'name' => $this->getName(),
            'description' => $this->getDescription(),
            'hint' => $this->getHint(),
            'value' => $this->getValue(),
            'type' => $this->getType(),
            'category' => $this->getCategory(),
            'defval' => $this->getDefaultValue(),
            'required' => $this->isRequired(),
            'source' => $this->getSource(),
            'note' => $this->getNote(),
            'secret' => $this->isSecret(),
            'manual' => $this->isManual(),
            'multiline' => $this->isMultiLine(), // Added multiLine to array
            'expiring' => $this->isExpiring(), // Added isExpiring to array
            'options' => $this->getOptions(),
        ];
    }
}
