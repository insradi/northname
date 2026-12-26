<?php

namespace App\Models;

use App\Enums\HolderChangeStatus;
use App\Registry\Data\ContactData;
use App\Registry\Data\ContactSet;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A domain on its way to another holder (P66, App\Portfolio\HolderChanges). Until the registry has made the change, the
 * domain keeps the holder it has.
 *
 * @property HolderChangeStatus $status
 * @property ?string $holder_key The key the registry emailed to the present holder
 * @property ?Carbon $key_sent_at
 * @property ?string $problem
 * @property ?Carbon $ended_at
 */
#[Fillable(['domain_id', 'account_id', 'contact_id', 'requested_by', 'domain_move_id', 'status', 'holder_key', 'key_sent_at', 'problem', 'ended_at'])]
#[Hidden(['holder_key'])]
class HolderChange extends Model
{
    use HasUuids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => HolderChangeStatus::class,
            'holder_key' => 'encrypted',
            'key_sent_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Domain, $this>
     */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * The new holder.
     *
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * The move between accounts that brought it, if one did.
     *
     * @return BelongsTo<DomainMove, $this>
     */
    public function move(): BelongsTo
    {
        return $this->belongsTo(DomainMove::class, 'domain_move_id');
    }

    /**
     * What the registry is to have afterwards: the new holder in every role.
     */
    public function contacts(): ContactSet
    {
        return new ContactSet(ContactData::fromContact($this->contact()->firstOrFail()));
    }
}
