<?php

namespace App\Privacy\Rules;

use App\Privacy\IpAddress;
use App\Privacy\Period;
use App\Privacy\RetentionRule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Evidence kept with an order: the address its terms were accepted from (P30) and why fraud screening scored it as it
 * did (P47). Kept while claims about the order can be made, then shortened and removed. The score and the decision
 * stay.
 */
final class OrderEvidence implements RetentionRule
{
    public function key(): string
    {
        return 'order_evidence';
    }

    public function data(): string
    {
        return __('The address you accepted our terms from, and why an order was checked for fraud');
    }

    public function period(): string
    {
        return __(':period after the order; then the address is shortened and the reasons removed', ['period' => Period::years($this->years())]);
    }

    public function reason(): string
    {
        return __('Proof of what was agreed, and of why an order was held, while claims about it can still be made.');
    }

    public function apply(CarbonImmutable $now): int
    {
        $before = $now->subYears($this->years());

        // By query, so the orders' updated_at stays: it tells when an order was last in use (App\Privacy\HolderUse).
        return IpAddress::shortenOlder('order_agreements', 'ip_address', 'accepted_at', $before)
            + DB::table('orders')
                ->where('created_at', '<', $before)
                ->where(fn ($query) => $query->whereNotNull('risk_signals')->orWhereNotNull('risk_ip')->orWhereNotNull('review_note'))
                ->update(['risk_signals' => null, 'risk_ip' => null, 'review_note' => null]);
    }

    private function years(): int
    {
        return config()->integer('northname.retention.order_evidence_years');
    }
}
