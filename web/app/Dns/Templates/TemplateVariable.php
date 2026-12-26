<?php

namespace App\Dns\Templates;

use App\Dns\Records\RecordText;

/**
 * A value a template needs from the customer (P63), such as a verification code or the address a service gave them.
 * `kind` picks the label and help text (TemplateTexts); `strip` is a prefix people often paste along with the value
 * ("google-site-verification="), which is taken off. An optional variable left empty leaves out the records that use
 * it, so DKIM, for example, can be added later.
 */
final readonly class TemplateVariable
{
    /**
     * @param  list<string>  $options  Allowed values, shown as a choice
     */
    public function __construct(
        public string $name,
        public string $kind,
        public ?string $example = null,
        public ?string $default = null,
        public ?string $strip = null,
        public bool $optional = false,
        public array $options = [],
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(string $name, array $data): self
    {
        $options = [];

        foreach (is_array($data['options'] ?? null) ? $data['options'] : [] as $option) {
            if (is_string($option)) {
                $options[] = $option;
            }
        }

        return new self(
            $name,
            is_string($data['kind'] ?? null) ? $data['kind'] : 'record_value',
            is_string($data['example'] ?? null) ? $data['example'] : null,
            is_string($data['default'] ?? null) ? $data['default'] : null,
            is_string($data['strip'] ?? null) && $data['strip'] !== '' ? $data['strip'] : null,
            ($data['optional'] ?? false) === true,
            $options,
        );
    }

    /**
     * The value as typed, trimmed, without the quotes and the prefix people paste along with it. A DKIM key copied
     * over several lines becomes one.
     */
    public function clean(string $value): string
    {
        $value = trim($value);
        $strings = RecordText::quotedStrings($value);

        if ($strings !== null) {
            $value = trim(implode('', $strings));
        }

        if ($this->strip !== null && str_starts_with(strtolower($value), strtolower($this->strip))) {
            $value = trim(substr($value, strlen($this->strip)));
        }

        if ($this->kind === 'dkim') {
            $value = (string) preg_replace('/\s+/', ' ', $value);
        }

        return $value;
    }

    /**
     * The number at the end of the name, which tells apart variables of one kind ("dkim2" is DKIM record 2).
     */
    public function number(): ?string
    {
        return preg_match('/(\d+)$/', $this->name, $match) === 1 ? $match[1] : null;
    }
}
