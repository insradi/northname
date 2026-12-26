<?php

namespace App\Privacy\Rules;

use App\Models\Contact;
use App\Privacy\Anonymiser;
use App\Privacy\HolderUse;
use App\Privacy\Period;
use App\Privacy\RetentionRule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * Holder details no domain or order has used for a long time are removed from the account's list: anonymised and
 * set aside, since old orders and domains still point to them. The account's saved holder stays while the account
 * does.
 */
final class UnusedHolders implements RetentionRule
{
    public function __construct(private readonly Anonymiser $anonymiser) {}

    public function key(): string
    {
        return 'unused_holders';
    }

    public function data(): string
    {
        return __('Holder details that no domain or order uses any more, other than your account’s saved holder');
    }

    public function period(): string
    {
        return __('Removed :period after they were last used', ['period' => Period::months($this->months())]);
    }

    public function reason(): string
    {
        return __('Details nobody uses aren’t kept. Enter them again when you need them.');
    }

    public function apply(CarbonImmutable $now): int
    {
        $before = $now->subMonths($this->months());
        $changed = 0;

        Contact::query()
            ->where('is_default', false)
            ->whereHas('account', fn ($query) => $query->whereNull('closed_at'))
            ->where('updated_at', '<', $before)
            ->chunkById(200, function (Collection $contacts) use ($before, &$changed): void {
                foreach ($contacts as $contact) {
                    if (HolderUse::inUse($contact) || HolderUse::lastUsed($contact)->greaterThan($before)) {
                        continue;
                    }

                    $this->anonymiser->contact($contact);
                    $changed++;
                }
            });

        return $changed;
    }

    private function months(): int
    {
        return config()->integer('northname.retention.unused_holder_months');
    }
}
