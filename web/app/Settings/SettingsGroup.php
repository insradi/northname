<?php

namespace App\Settings;

use InvalidArgumentException;

/**
 * A group of settings shown on one admin page. Subclasses list their definitions once and add typed getters.
 */
abstract class SettingsGroup
{
    public function __construct(protected SettingsRepository $settings) {}

    abstract public static function key(): string;

    abstract public static function label(): string;

    /**
     * @return list<SettingDefinition>
     */
    abstract public static function definitions(): array;

    public static function definition(string $key): SettingDefinition
    {
        foreach (static::definitions() as $definition) {
            if ($definition->key === $key) {
                return $definition;
            }
        }

        throw new InvalidArgumentException('Unknown setting '.static::key().'.'.$key);
    }

    /**
     * Labels of required settings that are empty, optionally for one section only.
     *
     * @return list<string>
     */
    public function missingRequired(?string $section = null): array
    {
        $missing = [];

        foreach (static::definitions() as $definition) {
            if (! $definition->required || ($section !== null && $definition->section !== $section)) {
                continue;
            }

            if ($definition->type === SettingType::NodeSecret) {
                continue; // Never stored on server; the settings page shows whether node has confirmed it.
            }

            if (blank($this->value($definition->key))) {
                $missing[] = $definition->label;
            }
        }

        return $missing;
    }

    public function value(string $key): mixed
    {
        return $this->settings->get(static::key(), $key) ?? static::definition($key)->default;
    }

    protected function string(string $key): ?string
    {
        $value = $this->value($key);

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    protected function requiredString(string $key): string
    {
        return $this->string($key) ?? throw MissingSettingException::for(static::label(), static::definition($key)->label);
    }

    protected function bool(string $key): bool
    {
        return (bool) $this->value($key);
    }

    protected function int(string $key): ?int
    {
        $value = $this->value($key);

        return is_numeric($value) ? (int) $value : null;
    }
}
