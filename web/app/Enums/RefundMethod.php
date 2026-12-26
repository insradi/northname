<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasLabel;

enum RefundMethod: string implements HasLabel
{
    use HasHeadlineLabel;

    case AccountCredit = 'account_credit';
    case OriginalMethod = 'original_method';

    /** Paid back by bank transfer, because the money came in that way or the gateway can't refund it (P36). */
    case BankTransfer = 'bank_transfer';

    /** Account credit paid out to the customer's bank on request (P36). Not a correction of a sale. */
    case CreditWithdrawal = 'credit_withdrawal';

    /**
     * Money that actually leaves Northname, so it needs a credit note. Credit refunds stay inside the account, and a
     * withdrawal pays out credit that was never invoiced as a sale.
     */
    public function needsCreditNote(): bool
    {
        return $this === self::OriginalMethod || $this === self::BankTransfer;
    }

    /** Staff send these by hand, so they wait as `pending` until someone confirms the transfer. */
    public function isManual(): bool
    {
        return $this === self::BankTransfer || $this === self::CreditWithdrawal;
    }
}
