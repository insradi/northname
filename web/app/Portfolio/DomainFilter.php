<?php

namespace App\Portfolio;

use App\Enums\DomainStatus;
use App\Http\Controllers\AccountDomainController;
use App\Models\Account;
use App\Models\Domain;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;

/**
 * Which of an account's domains the list shows: by where they stand, and by what was searched for. The same filter picks
 * them when a customer takes all the domains of the list at once (P66).
 */
final readonly class DomainFilter
{
    public const FILTERS = ['current', 'expiring', 'pending', 'expired', 'gone', 'all'];

    private function __construct(public string $status, public string $search) {}

    public static function from(Request $request): self
    {
        $status = $request->input('status');

        return new self(
            is_string($status) && in_array($status, self::FILTERS, true) ? $status : 'current',
            mb_strtolower(trim($request->string('q')->toString())),
        );
    }

    /**
     * @return HasMany<Domain, Account>
     */
    public function query(Account $account): HasMany
    {
        $query = $account->domains();
        $statuses = match ($this->status) {
            'current' => AccountDomainController::CURRENT,
            'expiring' => [DomainStatus::Active->value],
            'pending' => [DomainStatus::PendingPayment->value, DomainStatus::Provisioning->value, DomainStatus::TransferPending->value],
            'expired' => [DomainStatus::Expired->value, DomainStatus::Redemption->value],
            'gone' => [DomainStatus::TransferredOut->value, DomainStatus::Deleted->value, DomainStatus::Failed->value],
            default => null,
        };

        if ($statuses !== null) {
            $query->whereIn('status', $statuses);
        }

        if ($this->status === 'expiring') {
            $query->where('expires_at', '<=', now()->addDays(config()->integer('northname.client_area.expiring_days')));
        }

        if ($this->search !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $this->search).'%';
            $query->where(fn ($where) => $where->where('name', 'like', $like)->orWhere('unicode_name', 'like', $like));
        }

        return $query;
    }
}
