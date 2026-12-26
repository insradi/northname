<?php

namespace App\Health;

use App\Enums\HealthSeverity;

/**
 * Everything one health check found for a domain (P64). Its status is the worst finding.
 */
final readonly class HealthReport
{
    /**
     * @param  list<Finding>  $findings
     */
    public function __construct(public array $findings) {}

    public function status(): HealthSeverity
    {
        $worst = HealthSeverity::Ok;

        foreach ($this->findings as $finding) {
            if ($finding->severity->rank() > $worst->rank()) {
                $worst = $finding->severity;
            }
        }

        return $worst;
    }

    public function has(string $code): bool
    {
        return $this->find($code) !== null;
    }

    public function find(string $code): ?Finding
    {
        foreach ($this->findings as $finding) {
            if ($finding->code === $code) {
                return $finding;
            }
        }

        return null;
    }

    /**
     * The findings, the ones that matter most first.
     *
     * @return list<Finding>
     */
    public function sorted(): array
    {
        $findings = $this->findings;
        usort($findings, fn (Finding $a, Finding $b): int => $b->severity->rank() <=> $a->severity->rank());

        return $findings;
    }
}
