<?php

namespace App\Tools;

/**
 * The free tools (P70, /{locale}/tools): anyone may use them, without signing in.
 */
enum Tool: string
{
    case Dns = 'dns';
    case Dnssec = 'dnssec';
    case Email = 'email';
    case Whois = 'whois';

    public function route(): string
    {
        return 'tools.'.$this->value;
    }

    public function title(): string
    {
        return match ($this) {
            self::Dns => __('DNS lookup'),
            self::Dnssec => __('DNSSEC check'),
            self::Email => __('SPF and DMARC check'),
            self::Whois => __('WHOIS lookup'),
        };
    }

    public function summary(): string
    {
        return match ($this) {
            self::Dns => __('See the DNS records of any domain, straight from its own nameservers, and whether they all give the same answer.'),
            self::Dnssec => __('See whether a domain’s DNSSEC is on and valid, and where it breaks if it isn’t.'),
            self::Email => __('See whether a domain’s email records are right: its mail servers, who may send in its name, and what becomes of forgeries.'),
            self::Whois => __('See whether a domain is taken, who its registrar is, when it expires and what its status means.'),
        };
    }

    /**
     * What the field asks for.
     */
    public function label(): string
    {
        return match ($this) {
            self::Dns => __('Name'),
            self::Dnssec, self::Whois => __('Domain'),
            self::Email => __('Domain or email address'),
        };
    }
}
