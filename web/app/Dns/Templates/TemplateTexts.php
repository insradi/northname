<?php

namespace App\Dns\Templates;

use App\Enums\DnsTemplateCategory;

/**
 * What customers read about the built-in templates (P63), in their language. The files in resources/dns-templates
 * carry brands and record data only; their English `description` is for the Domain Connect format. A Domain Connect
 * template imported by staff speaks in the service's own words.
 */
final class TemplateTexts
{
    public static function category(DnsTemplateCategory $category): string
    {
        return match ($category) {
            DnsTemplateCategory::Email => __('Email'),
            DnsTemplateCategory::Sites => __('Websites and shops'),
            DnsTemplateCategory::Hosting => __('Developer hosting'),
            DnsTemplateCategory::Verification => __('Verification'),
            DnsTemplateCategory::Security => __('Email security and certificates'),
            DnsTemplateCategory::Defaults => __('What a new zone starts with'),
        };
    }

    public static function description(Template $template): string
    {
        if ($template->source !== Template::BUILT_IN) {
            return $template->description;
        }

        $service = ['service' => $template->serviceName];

        return match ($template->serviceId) {
            'spf' => __('Adds senders to the domain’s SPF record, or makes one. The senders already in it stay.'),
            'dmarc' => __('Sets the domain’s DMARC policy and where its reports go. It replaces the DMARC record already there.'),
            'mta-sts' => __('Asks other mail servers to deliver to the domain only over verified TLS, and where to report failures. The policy file itself is served by the host you name.'),
            'bimi' => __('Shows your logo beside your email in inboxes that support BIMI. It needs DMARC at quarantine or reject.'),
            'caa-letsencrypt' => __('Allows Let’s Encrypt to issue certificates for the domain. Once a domain has CAA records, only the authorities they name may.'),
            'caa' => __('Allows the certificate authority you name to issue certificates for the domain.'),
            'no-email' => __('Puts back the records a new zone starts with: the domain sends and receives no email, so nobody can send email in its name.'),
            default => match ($template->category) {
                DnsTemplateCategory::Email => __('Email for the domain with :service.', $service),
                DnsTemplateCategory::Sites => $template->hostRequired
                    ? __('A :service site on a name below the domain, such as www or blog.', $service)
                    : __('A :service site on the domain.', $service),
                DnsTemplateCategory::Hosting => $template->hostRequired
                    ? __('A site or app on :service, on a name below the domain.', $service)
                    : __('A site or app on :service, on the domain.', $service),
                DnsTemplateCategory::Verification => __('Shows :service that the domain is yours.', $service),
                default => $template->serviceName,
            },
        };
    }

    /**
     * The label of a variable's field. Variables of one kind in one template are told apart by the number their
     * names end in ("DKIM host name 2").
     */
    public static function label(Template $template, TemplateVariable $variable): string
    {
        $label = match ($variable->kind) {
            'verification' => __('Verification code'),
            'verification_name' => __('Verification record name'),
            'verification_target' => __('Verification record target'),
            'verification_value' => __('Verification record value'),
            'dkim' => __('DKIM key'),
            'dkim_selector' => __('DKIM selector'),
            'dkim_target' => __('DKIM host name'),
            'ip' => __('IPv4 address'),
            'ipv6' => __('IPv6 address'),
            'target' => __('Target host name'),
            'site' => __('Your name at :service', ['service' => $template->serviceName]),
            'mx' => __('Mail server'),
            'spf_include' => __('SPF domain'),
            'record_name' => __('Record name'),
            'spf_rules' => __('Senders'),
            'dmarc_policy' => __('Policy'),
            'report_email' => __('Email address for reports'),
            'policy_id' => __('Policy ID'),
            'policy_host' => __('Host serving the policy'),
            'logo_url' => __('Logo address'),
            'did' => __('DID'),
            'ca' => __('Certificate authority'),
            default => $template->source === Template::BUILT_IN ? __('Record value') : $variable->name,
        };

        $number = $variable->number();

        return $number === null || $template->source !== Template::BUILT_IN ? $label : $label.' '.$number;
    }

    public static function help(Template $template, TemplateVariable $variable): ?string
    {
        if ($template->source !== Template::BUILT_IN) {
            return null;
        }

        $service = ['service' => $template->serviceName];

        return match ($variable->kind) {
            'verification' => __(':service shows the code when you add the domain there.', $service),
            'verification_name' => __('The name of the record :service asks for, without the domain.', $service),
            'verification_target' => __('Where :service asks that record to point.', $service),
            'verification_value' => __('The value of the record :service asks for.', $service),
            'dkim' => __('The DKIM record’s value from :service. It starts with v=DKIM1.', $service),
            'dkim_selector' => __('The first part of the DKIM record’s name, before ._domainkey.'),
            'dkim_target' => __('The host name :service gives for this DKIM record.', $service),
            'ip' => __('The IPv4 address :service gives.', $service),
            'ipv6' => __('The IPv6 address :service gives.', $service),
            'target' => __('The host name :service tells you to point the name at.', $service),
            'site' => __('The name of your site or app in its :service address.', $service),
            'mx' => __('The mail server :service gives in its setup instructions.', $service),
            'spf_include' => __('The domain :service gives for SPF, the part after include:.', $service),
            'record_name' => __('The name of the record, without the domain.'),
            'spf_rules' => __('Mechanisms separated by spaces, such as include:_spf.example.com or ip4:192.0.2.1. The ones already in the record stay.'),
            'dmarc_policy' => __('none only collects reports, quarantine sends failing email to spam, and reject refuses it. Start with none or quarantine, and read the reports first.'),
            'report_email' => __('Reports arrive every day and can be many, so a mailbox of their own is a good idea.'),
            'policy_id' => __('Letters and digits. Change it whenever the policy file changes, for example to the date.'),
            'policy_host' => __('The host that serves the policy file for you, as the provider of that service tells you.'),
            'logo_url' => __('The https address of the logo: an SVG file in the Tiny PS profile.'),
            'did' => __('Bluesky shows it when you change your handle to the domain. It starts with did:plc: or did:web:.'),
            'ca' => __('The domain the certificate authority uses in CAA records, such as sectigo.com.'),
            default => null,
        };
    }
}
