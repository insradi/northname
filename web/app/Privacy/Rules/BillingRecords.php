<?php

namespace App\Privacy\Rules;

use App\Privacy\Period;
use App\Privacy\RetentionRule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The bookkeeping records: kept as long as the Accounting Act asks, even after a customer closes their account
 * (GDPR art. 17(3)(b)). After that the amounts, numbers and dates stay for the books' sake; the names, addresses and
 * bank details in them go. Nothing is touched before the end of the year the period ends in.
 */
final class BillingRecords implements RetentionRule
{
    public function key(): string
    {
        return 'billing_records';
    }

    public function data(): string
    {
        return __('Orders, invoices, credit notes, payments, refunds, account credit and bank statements');
    }

    public function period(): string
    {
        return __(':period after the end of the year they belong to, even if you close your account; then the names, addresses and bank details in them are removed', ['period' => Period::years($this->years())]);
    }

    public function reason(): string
    {
        return __('The Accounting Act and tax rules require them.');
    }

    public function apply(CarbonImmutable $now): int
    {
        // Records of year Y are kept to the end of year Y + the period.
        $before = $now->startOfYear()->subYears($this->years());

        $invoices = 0;

        DB::table('invoices')->select(['id', 'buyer'])->where('issued_at', '<', $before)->chunkById(200, function ($rows) use (&$invoices): void {
            foreach ($rows as $row) {
                $buyer = json_decode((string) $row->buyer, true);

                if (! is_array($buyer) || ($buyer['anonymised'] ?? false) === true) {
                    continue;
                }

                // The country stays: it decided the invoice's VAT.
                DB::table('invoices')->where('id', $row->id)->update(['buyer' => json_encode(array_filter([
                    'anonymised' => true,
                    'country' => $buyer['country'] ?? null,
                ]))]);
                $invoices++;
            }
        });

        return $invoices
            + DB::table('bank_statement_entries')
                ->where('created_at', '<', $before)
                ->where(fn ($query) => $query->whereNotNull('payer_name')->orWhereNotNull('message'))
                ->update(['payer_name' => null, 'message' => null])
            + DB::table('refunds')
                ->where('created_at', '<', $before)
                ->where(fn ($query) => $query->whereNotNull('payout_iban')->orWhereNotNull('payout_name'))
                ->update(['payout_iban' => null, 'payout_name' => null])
            + DB::table('payments')->where('created_at', '<', $before)->whereNotNull('raw')->update(['raw' => null])
            + DB::table('orders')
                ->where('created_at', '<', $before)
                ->where(fn ($query) => $query->whereNotNull('user_id')->orWhereNotNull('contact_id'))
                ->update(['user_id' => null, 'contact_id' => null]);
    }

    private function years(): int
    {
        return config()->integer('northname.retention.billing_years');
    }
}
