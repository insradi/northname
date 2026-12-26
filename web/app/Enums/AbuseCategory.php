<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * What an abuse report says a domain is used for (P48). The labels are the admin's; customers and reporters read
 * App\Support\AbuseTexts. Child sexual abuse material goes to a restricted queue of its own.
 */
enum AbuseCategory: string implements HasColor, HasLabel
{
    case Phishing = 'phishing';
    case Malware = 'malware';
    case Spam = 'spam';
    case Csam = 'csam';
    case Trademark = 'trademark';
    case Other = 'other';
    // Not abuse: a request for a domain's registration data, which the law has registrars answer within 72 hours
    // (Act 917/2014 § 170 point 10, P53). It uses the same queue, deadlines and reminders.
    case DataRequest = 'data_request';

    public function isRestricted(): bool
    {
        return $this === self::Csam;
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Phishing => 'Phishing',
            self::Malware => 'Malware',
            self::Spam => 'Spam',
            self::Csam => 'Child sexual abuse material',
            self::Trademark => 'Trademark',
            self::Other => 'Other',
            self::DataRequest => 'Request for registration data',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Csam => 'danger',
            self::Phishing, self::Malware => 'warning',
            self::DataRequest => 'info',
            self::Spam, self::Trademark, self::Other => 'gray',
        };
    }
}
