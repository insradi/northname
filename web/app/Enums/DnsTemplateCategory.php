<?php

namespace App\Enums;

/**
 * How the built-in DNS templates (P63) are grouped on the templates page. Labels are translated in
 * App\Dns\Templates\TemplateTexts.
 */
enum DnsTemplateCategory: string
{
    case Email = 'email';
    case Sites = 'sites';
    case Hosting = 'hosting';
    case Verification = 'verification';
    case Security = 'security';
    case Defaults = 'defaults';
}
