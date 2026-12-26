<?php

namespace Northname\EppWorker\Epp;

/**
 * Building EPP requests. Every value goes through escape(); nothing is ever put into XML unescaped.
 */
final class Xml
{
    public const NS_EPP = 'urn:ietf:params:xml:ns:epp-1.0';

    public const NS_DOMAIN = 'urn:ietf:params:xml:ns:domain-1.0';

    public const NS_CONTACT = 'urn:ietf:params:xml:ns:contact-1.0';

    public const NS_HOST = 'urn:ietf:params:xml:ns:host-1.0';

    public const NS_SECDNS = 'urn:ietf:params:xml:ns:secDNS-1.1';

    /** Traficom's own extension (EPP_interface.pdf, login example). */
    public const NS_DOMAIN_EXT = 'urn:ietf:params:xml:ns:domain-ext-1.0';

    public static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * A <command> with its client transaction ID.
     */
    public static function command(string $inner, string $clientTransactionId): string
    {
        return self::document('<command>'.$inner.'<clTRID>'.self::escape($clientTransactionId).'</clTRID></command>');
    }

    public static function hello(): string
    {
        return self::document('<hello/>');
    }

    public static function document(string $inner): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="no"?><epp xmlns="'.self::NS_EPP.'">'.$inner.'</epp>';
    }
}
