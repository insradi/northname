<?php

namespace App\Health;

use App\Enums\HealthSeverity;

/**
 * One thing the health check found (P64): which check, a code such as `mail.spf_missing`, how much it matters, and
 * the facts behind it (names, dates, counts). The words are never stored: HealthTexts writes them in the reader's
 * language when the finding is shown.
 */
final readonly class Finding
{
    /**
     * @param  array<string, string|int|list<string>>  $params
     */
    public function __construct(
        public string $check,
        public string $code,
        public HealthSeverity $severity,
        public array $params = [],
    ) {}

    /**
     * @param  array<string, string|int|list<string>>  $params
     */
    public static function of(string $code, HealthSeverity $severity, array $params = []): self
    {
        return new self(explode('.', $code)[0], $code, $severity, $params);
    }

    /**
     * @return array{check: string, code: string, severity: string, params: array<string, string|int|list<string>>}
     */
    public function toArray(): array
    {
        return ['check' => $this->check, 'code' => $this->code, 'severity' => $this->severity->value, 'params' => $this->params];
    }

    /**
     * A finding as it was stored; null when it isn't one.
     */
    public static function fromArray(mixed $data): ?self
    {
        if (! is_array($data) || ! is_string($data['check'] ?? null) || ! is_string($data['code'] ?? null) || ! is_string($data['severity'] ?? null)) {
            return null;
        }

        $severity = HealthSeverity::tryFrom($data['severity']);
        $params = [];

        foreach (is_array($data['params'] ?? null) ? $data['params'] : [] as $key => $value) {
            if (is_string($value) || is_int($value)) {
                $params[(string) $key] = $value;
            } elseif (is_array($value)) {
                $params[(string) $key] = array_values(array_filter($value, is_string(...)));
            }
        }

        return $severity === null ? null : new self($data['check'], $data['code'], $severity, $params);
    }
}
