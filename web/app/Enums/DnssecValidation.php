<?php

namespace App\Enums;

/**
 * What DNSSEC validation from the root says about a name (P64): secure (signed, and the chain holds), insecure
 * (cleanly unsigned), bogus (signed, but the chain is broken), or unknown when it could not be told.
 */
enum DnssecValidation: string
{
    case Secure = 'secure';
    case Insecure = 'insecure';
    case Bogus = 'bogus';
    case Unknown = 'unknown';
}
