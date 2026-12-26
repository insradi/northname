<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An address our email can't reach (P44): it bounced for good, or its owner marked our email as spam. Staff see it on
 * the customer's account and clear it once the address is put right.
 *
 * @property string $address
 * @property string $reason
 * @property ?string $detail
 * @property Carbon $first_seen_at
 * @property Carbon $last_seen_at
 * @property ?Carbon $cleared_at
 */
#[Fillable(['address', 'reason', 'detail', 'mail_log_id', 'first_seen_at', 'last_seen_at', 'cleared_at', 'cleared_by'])]
class UndeliverableEmail extends Model
{
    public const BOUNCE = 'bounce';

    public const COMPLAINT = 'complaint';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'cleared_at' => 'datetime',
        ];
    }

    public function isOpen(): bool
    {
        return $this->cleared_at === null;
    }

    /**
     * Which of these addresses are flagged and not cleared.
     *
     * @param  array<array-key, mixed>  $addresses
     * @return list<string>
     */
    public static function openAmong(array $addresses): array
    {
        $wanted = [];

        foreach ($addresses as $address) {
            if (is_string($address) && $address !== '') {
                $wanted[] = mb_strtolower($address);
            }
        }

        if ($wanted === []) {
            return [];
        }

        $open = [];

        foreach (self::query()->whereIn('address', $wanted)->whereNull('cleared_at')->pluck('address') as $address) {
            if (is_string($address)) {
                $open[] = $address;
            }
        }

        return $open;
    }

    /**
     * @return BelongsTo<MailLog, $this>
     */
    public function mailLog(): BelongsTo
    {
        return $this->belongsTo(MailLog::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function clearedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cleared_by');
    }
}
