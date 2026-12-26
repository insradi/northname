<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum RegistryOperationStatus: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    case Queued = 'queued';
    case Running = 'running';
    case Retrying = 'retrying';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case NeedsHuman = 'needs_human';
    case Cancelled = 'cancelled';

    /** Handed to a person to do by hand (the .ax queue); it ends when they report the result. */
    case Waiting = 'waiting';

    /**
     * Waiting for a worker: a job may claim it once `available_at` has passed.
     */
    public function isRunnable(): bool
    {
        return $this === self::Queued || $this === self::Retrying;
    }

    /**
     * Staff may run it again now or cancel it.
     */
    public function isOpen(): bool
    {
        return $this->isRunnable() || $this === self::NeedsHuman || $this === self::Waiting;
    }

    /**
     * Nothing more will happen to it.
     */
    public function isFinished(): bool
    {
        return $this === self::Succeeded || $this === self::Failed || $this === self::Cancelled;
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Succeeded => 'success',
            self::Running => 'info',
            self::Retrying, self::Waiting => 'warning',
            self::Failed, self::NeedsHuman => 'danger',
            self::Queued, self::Cancelled => 'gray',
        };
    }
}
