<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * What the service box last said about itself (P60). One row.
 *
 * @property ?CarbonInterface $last_seen_at
 * @property ?string $agent_version
 * @property ?string $applied_version
 * @property ?string $wanted_version
 * @property ?CarbonInterface $applied_at
 * @property ?string $error
 * @property ?array<string, bool> $services
 * @property ?list<array{host: string, state: string, expires_at?: ?string, error?: ?string}> $certificates Its own names, and customers' that have a problem
 * @property ?int $certificates_wanted
 * @property ?int $certificates_working
 * @property ?int $mail_queue
 * @property ?int $mail_late Messages that have waited for over an hour, though not those over a domain's share of the day
 * @property ?string $mail_late_reason
 * @property ?list<string> $failed_units
 * @property ?int $disk_free_percent
 */
#[Fillable([
    'last_seen_at', 'agent_version', 'applied_version', 'wanted_version', 'applied_at', 'error', 'services', 'certificates',
    'certificates_wanted', 'certificates_working',
    'mail_queue', 'mail_late', 'mail_late_reason', 'failed_units', 'disk_free_percent',
])]
class ServiceBoxStatus extends Model
{
    protected $table = 'service_box_status';

    public static function current(): ?self
    {
        return static::query()->first();
    }

    public function isOnline(): bool
    {
        return $this->last_seen_at !== null
            && $this->last_seen_at->gte(now()->subMinutes(config()->integer('northname.service_box.stale_minutes')));
    }

    public function isCurrent(): bool
    {
        return $this->applied_version !== null && $this->applied_version === $this->wanted_version;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
            'applied_at' => 'datetime',
            'services' => 'array',
            'certificates' => 'array',
            'failed_units' => 'array',
            'certificates_wanted' => 'integer',
            'certificates_working' => 'integer',
            'mail_queue' => 'integer',
            'mail_late' => 'integer',
            'disk_free_percent' => 'integer',
        ];
    }
}
