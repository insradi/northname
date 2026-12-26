<?php

namespace App\Enums;

/**
 * What a website's certificate looks like to a browser (P64).
 */
enum TlsState: string
{
    case Valid = 'valid';
    case Expired = 'expired';
    case NameMismatch = 'name_mismatch';
    case Untrusted = 'untrusted';
    case None = 'none';
}
