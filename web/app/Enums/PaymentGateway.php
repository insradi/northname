<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasLabel;

enum PaymentGateway: string implements HasLabel
{
    use HasHeadlineLabel;

    case PayPal = 'paypal';
    case Btcpay = 'btcpay';
    case BankTransfer = 'bank_transfer';
    case AccountCredit = 'account_credit';

    /** The test payment of a demo (P76). No other shop has it. */
    case Demo = 'demo';
}
