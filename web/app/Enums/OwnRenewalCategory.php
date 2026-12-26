<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What kind of thing Northname itself must renew or pay (P55).
 */
enum OwnRenewalCategory: string implements HasLabel
{
    case Domain = 'domain';
    case TlsCertificate = 'tls_certificate';
    case EppCertificate = 'epp_certificate';
    case Dnssec = 'dnssec';
    case RegistryBalance = 'registry_balance';
    case RegistrarFee = 'registrar_fee';
    case RegistrarAgreement = 'registrar_agreement';
    case Hosting = 'hosting';
    case MailRelay = 'mail_relay';
    case EInvoiceOperator = 'einvoice_operator';
    case ApiKey = 'api_key';
    case Drill = 'drill';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Domain => 'Domain',
            self::TlsCertificate => 'TLS certificate',
            self::EppCertificate => 'EPP client certificate',
            self::Dnssec => 'DNSSEC',
            self::RegistryBalance => 'Registry balance',
            self::RegistrarFee => 'Registrar fee',
            self::RegistrarAgreement => 'Registrar agreement',
            self::Hosting => 'Servers and hosting',
            self::MailRelay => 'Mail relay',
            self::EInvoiceOperator => 'E-invoice operator',
            self::ApiKey => 'API key',
            self::Drill => 'Recovery drill',
            self::Other => 'Other',
        };
    }

    /**
     * When to remind staff, in days before the due date (0: the day itself and after). Let's Encrypt renews 30 days
     * ahead and PowerDNS re-signs every week (signatures normally have 7 to 14 days left), so for those only a late
     * one is worth a message.
     *
     * @return list<int>
     */
    public function remindDays(): array
    {
        return match ($this) {
            self::TlsCertificate => [7, 0],
            self::Dnssec => [5, 0],
            // An afternoon to find, not a contract to look into.
            self::Drill => [14, 0],
            default => array_values(array_map(intval(...), (array) config('northname.own_renewals.remind_days', [60, 30, 7, 0]))),
        };
    }
}
