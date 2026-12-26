<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasLabel;

enum LedgerEntryType: string implements HasLabel
{
    use HasHeadlineLabel;

    case TopUp = 'top_up';
    case OrderPayment = 'order_payment';
    case Refund = 'refund';
    case Withdrawal = 'withdrawal';
    case Adjustment = 'adjustment';

    /** Given, not paid in (P71): it pays for orders, but isn't paid out (App\Billing\BonusCredit). */
    case Bonus = 'bonus';
}
