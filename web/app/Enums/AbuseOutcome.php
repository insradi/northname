<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * How an abuse report ended (P48). The reporter hears it in general terms (AbuseReportClosed), never the details.
 */
enum AbuseOutcome: string implements HasLabel
{
    case DomainSuspended = 'domain_suspended';
    case ResolvedByHolder = 'resolved_by_holder';
    case NoAbuseFound = 'no_abuse_found';
    case NotOurDomain = 'not_our_domain';
    case Duplicate = 'duplicate';
    case Forwarded = 'forwarded';
    // Requests for registration data (P53).
    case DataGiven = 'data_given';
    case DataRefused = 'data_refused';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::DomainSuspended => 'Domain suspended',
            self::ResolvedByHolder => 'Put right by the holder',
            self::NoAbuseFound => 'No abuse found',
            self::NotOurDomain => 'Not our domain',
            self::Duplicate => 'Same as an earlier report',
            self::Forwarded => 'Passed on to the authorities',
            self::DataGiven => 'Registration data given',
            self::DataRefused => 'Registration data refused',
            self::Other => 'Other',
        };
    }
}
