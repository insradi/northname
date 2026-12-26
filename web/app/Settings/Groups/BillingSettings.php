<?php

namespace App\Settings\Groups;

use App\Settings\SettingDefinition;
use App\Settings\SettingsGroup;
use App\Settings\SettingType;

class BillingSettings extends SettingsGroup
{
    public static function key(): string
    {
        return 'billing';
    }

    public static function label(): string
    {
        return __('Billing');
    }

    public static function definitions(): array
    {
        return [
            new SettingDefinition(
                'new_orders',
                __('Take orders for new domains'),
                SettingType::Boolean,
                'Orders',
                default: true,
                help: __('Switch it off when the shop closes, or pauses. Nobody can register a domain or move one here any more. Those that customers have are renewed, restored and changed as before.'),
            ),
            new SettingDefinition('seller_name', __('Seller name'), SettingType::Text, 'Seller', required: true),
            new SettingDefinition('seller_address', __('Seller address'), SettingType::Textarea, 'Seller', required: true),
            new SettingDefinition('seller_email', __('Seller contact email'), SettingType::Email, 'Seller', required: true),
            new SettingDefinition('seller_phone', __('Seller phone'), SettingType::Text, 'Seller', help: __('The law asks a shop for a phone number (Consumer Protection Act 6:9). Shown with the name, address and email on the contact page and in the terms.'), rules: ['regex:/^\+?[0-9 ()-]{5,30}$/']),
            new SettingDefinition('seller_business_id', __('Business ID'), SettingType::Text, 'Seller', help: __('Printed on invoices and sent in e-invoices, if the seller has one.')),
            new SettingDefinition('seller_vat_id', __('Seller VAT ID'), SettingType::Text, 'Seller', help: __('Only once VAT is charged, e.g. FI12345678.')),
            new SettingDefinition('invoice_footer', __('Invoice footer text'), SettingType::Textarea, 'Invoices', help: __('Printed on every invoice, e.g. why no VAT is charged.')),
            new SettingDefinition(
                'vat_enabled',
                __('Charge VAT'),
                SettingType::Boolean,
                'Invoices',
                default: false,
                help: __('Off while the seller isn’t registered for VAT. The rules are the EU’s, for a seller in the country set as SHOP_COUNTRY in infra/hosts.conf. Check Billing → VAT rates before switching it on.'),
            ),
            // E-invoices are off by default and nothing about them is shown while the switch is off.
            new SettingDefinition(
                'einvoicing_enabled',
                __('Offer e-invoices'),
                SettingType::Boolean,
                'E-invoices',
                default: false,
                help: __('When on, business customers can give an e-invoice address and staff can download Finvoice 3.0 and Peppol BIS 3.0 files.'),
            ),
            // Fraud screening (P47). Every order is scored; above the threshold it waits for a person.
            new SettingDefinition(
                'fraud_screening_enabled',
                __('Screen orders for fraud'),
                SettingType::Boolean,
                'Fraud screening',
                default: true,
                help: __('A paid order that scores above the threshold waits in Billing → Orders to review instead of registering.'),
            ),
            new SettingDefinition(
                'fraud_review_score',
                __('Score that needs a person'),
                SettingType::Integer,
                'Fraud screening',
                default: 40,
                help: __('Signals are worth 15–40 points each. Lower catches more and asks more of you.'),
                rules: ['integer', 'between:1,500'],
            ),
            new SettingDefinition(
                'fraud_first_order_eur',
                __('A first order counts as large above (€)'),
                SettingType::Integer,
                'Fraud screening',
                default: 300,
                rules: ['integer', 'between:0,100000'],
            ),
            new SettingDefinition(
                'fraud_orders_per_day',
                __('Orders from one account in 24 h before it counts'),
                SettingType::Integer,
                'Fraud screening',
                default: 5,
                rules: ['integer', 'between:1,1000'],
            ),
            new SettingDefinition(
                'fraud_failed_payments_per_day',
                __('Unpaid or cancelled orders in 24 h before it counts'),
                SettingType::Integer,
                'Fraud screening',
                default: 3,
                rules: ['integer', 'between:1,1000'],
            ),
            new SettingDefinition(
                'fraud_brand_names',
                __('Brands and banks to watch for'),
                SettingType::Textarea,
                'Fraud screening',
                default: "paypal\nnordea\nosuuspankki\nverkkopankki\nmicrosoft\napple\ngoogle\namazon\nfacebook\ninstagram\nnetflix\nposti\ntraficom\nvero\nkela",
                help: __('One per line. A name that contains one of these, or is a letter or two away from it, is flagged.'),
            ),
            // Credit for customers who bring others (P71). What was promised to somebody stays promised when these change.
            new SettingDefinition(
                'invitations_enabled',
                __('Give credit for new customers that others bring'),
                SettingType::Boolean,
                'Invitations',
                default: false,
                help: __('Every customer then has a link to pass on. Both get account credit :days days after the new customer’s order was paid, unless the money went back. That credit pays for orders and is never paid out.', ['days' => config()->integer('northname.invitations.hold_days')]),
            ),
            new SettingDefinition('invitation_inviter_eur', __('Credit for the customer who invited (€)'), SettingType::Integer, 'Invitations', default: 5, rules: ['integer', 'between:0,1000']),
            new SettingDefinition('invitation_invited_eur', __('Credit for the new customer (€)'), SettingType::Integer, 'Invitations', default: 5, rules: ['integer', 'between:0,1000']),
            new SettingDefinition(
                'invitation_least_order_eur',
                __('The new customer’s order has to be worth at least (€)'),
                SettingType::Integer,
                'Invitations',
                default: 20,
                help: __('After discounts. Keep it well above the two amounts together, or inviting oneself pays.'),
                rules: ['integer', 'between:0,10000'],
            ),
            // The VAT registration threshold watch (P54): Northname sells without VAT while a year's sales stay under it.
            new SettingDefinition(
                'vat_threshold_eur',
                __('VAT registration threshold (€)'),
                SettingType::Integer,
                'VAT threshold',
                default: 20000,
                help: __('Finland\'s limit for a calendar year\'s sales: €20 000 from 2025. The dashboard compares sales (paid orders less refunds) with it, and staff are warned at 75 %, 90 % and when it is passed. Change it when the law does.'),
                rules: ['integer', 'between:1,10000000'],
            ),
            new SettingDefinition('einvoice_address', __('Our e-invoice address'), SettingType::Text, 'E-invoices', help: __('The OVT or IBAN address invoices are sent from.')),
            new SettingDefinition('einvoice_operator', __('Our operator ID'), SettingType::Text, 'E-invoices', help: __('The broker that carries the invoices, e.g. BAWCFI22.')),
            new SettingDefinition('peppol_id', __('Our Peppol ID'), SettingType::Text, 'E-invoices', help: __('Participant identifier with its scheme, e.g. 0216:12345678.')),
        ];
    }

    /**
     * Whether domains can be registered and moved here (App\Checkout\NewOrders).
     */
    public function takesNewOrders(): bool
    {
        return $this->bool('new_orders');
    }

    public function sellerName(): string
    {
        return $this->requiredString('seller_name');
    }

    public function sellerAddress(): string
    {
        return $this->requiredString('seller_address');
    }

    public function sellerEmail(): string
    {
        return $this->requiredString('seller_email');
    }

    public function sellerBusinessId(): ?string
    {
        return $this->string('seller_business_id');
    }

    public function sellerVatId(): ?string
    {
        return $this->string('seller_vat_id');
    }

    public function invoiceFooter(): ?string
    {
        return $this->string('invoice_footer');
    }

    public function vatEnabled(): bool
    {
        return $this->bool('vat_enabled');
    }

    public function fraudScreeningEnabled(): bool
    {
        return $this->bool('fraud_screening_enabled');
    }

    public function fraudReviewScore(): int
    {
        return $this->int('fraud_review_score') ?? 40;
    }

    public function fraudFirstOrderCents(): int
    {
        return ($this->int('fraud_first_order_eur') ?? 300) * 100;
    }

    public function fraudOrdersPerDay(): int
    {
        return $this->int('fraud_orders_per_day') ?? 5;
    }

    public function fraudFailedPaymentsPerDay(): int
    {
        return $this->int('fraud_failed_payments_per_day') ?? 3;
    }

    /**
     * @return list<string>
     */
    public function fraudBrandNames(): array
    {
        $lines = preg_split('/\R/', (string) $this->string('fraud_brand_names')) ?: [];

        return array_values(array_filter(array_map(trim(...), $lines), fn (string $line): bool => $line !== ''));
    }

    public function invitationsEnabled(): bool
    {
        return $this->bool('invitations_enabled');
    }

    public function invitationInviterCents(): int
    {
        return ($this->int('invitation_inviter_eur') ?? 0) * 100;
    }

    public function invitationInvitedCents(): int
    {
        return ($this->int('invitation_invited_eur') ?? 0) * 100;
    }

    public function invitationLeastOrderCents(): int
    {
        return ($this->int('invitation_least_order_eur') ?? 0) * 100;
    }

    public function vatThresholdCents(): int
    {
        return ($this->int('vat_threshold_eur') ?? 20000) * 100;
    }

    public function eInvoicingEnabled(): bool
    {
        return $this->bool('einvoicing_enabled');
    }

    public function eInvoiceAddress(): ?string
    {
        return $this->string('einvoice_address');
    }

    public function eInvoiceOperator(): ?string
    {
        return $this->string('einvoice_operator');
    }

    public function peppolId(): ?string
    {
        return $this->string('peppol_id');
    }
}
