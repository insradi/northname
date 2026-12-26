<?php

namespace App\Settings;

use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Describes one setting: drives the admin form, validation, typed getters and "what is missing" checks.
 */
final readonly class SettingDefinition
{
    /**
     * @param  array<string, string>  $options  Options of a select or of choices: value => label
     * @param  list<string|ValidationRule>  $rules  Extra Laravel validation rules
     */
    public function __construct(
        public string $key,
        public string $label,
        public SettingType $type = SettingType::Text,
        public string $section = 'General',
        public bool $required = false,
        public mixed $default = null,
        public ?string $help = null,
        public array $options = [],
        public array $rules = [],
        public bool $isSandboxSwitch = false,
        public bool $internal = false,
    ) {}

    public function isSecret(): bool
    {
        return $this->type === SettingType::Secret || $this->type === SettingType::NodeSecret;
    }
}
