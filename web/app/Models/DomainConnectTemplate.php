<?php

namespace App\Models;

use App\Dns\Templates\Template;
use App\Enums\DomainConnectTemplateStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;
use JsonException;

/**
 * A Domain Connect template staff imported (P63): one file from Domain-Connect/Templates at a fixed commit, or pasted
 * after review, kept exactly as imported. Services can use it only once staff have approved it. Imported templates
 * are data in this database, never files in the repository: that repository carries no licence.
 *
 * @property DomainConnectTemplateStatus $status
 * @property string $template
 */
#[Fillable([
    'provider_id', 'service_id', 'version', 'template', 'sha256', 'source_url', 'status', 'imported_by', 'approved_by',
    'approved_at',
])]
class DomainConnectTemplate extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => DomainConnectTemplateStatus::class,
            'version' => 'integer',
            'approved_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function importedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * The template the engine uses; null when the stored JSON can't be read (it was checked when imported).
     */
    public function toTemplate(): ?Template
    {
        try {
            $data = json_decode($this->template, true, 64, JSON_THROW_ON_ERROR);

            return is_array($data) ? Template::fromArray($data, Template::DOMAIN_CONNECT) : null;
        } catch (JsonException|InvalidArgumentException) {
            return null;
        }
    }

    /**
     * The approved template a service asks for, if there is one. Provider and service IDs are compared without
     * regard to case, as Domain Connect's own implementations do.
     */
    public static function approved(string $providerId, string $serviceId): ?self
    {
        return self::query()
            ->where('status', DomainConnectTemplateStatus::Approved->value)
            ->whereRaw('LOWER(provider_id) = ?', [strtolower($providerId)])
            ->whereRaw('LOWER(service_id) = ?', [strtolower($serviceId)])
            ->first();
    }
}
