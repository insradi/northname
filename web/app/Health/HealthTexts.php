<?php

namespace App\Health;

use App\Enums\HealthSeverity;
use App\Models\Domain;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonImmutable;

/**
 * What the health check's findings say, in the reader's language (P64): a title, what it means and what to do, and a
 * link to the place that fixes it, often a DNS template (P63). Findings store only codes and facts, so a report
 * reads right in whatever language it is opened in.
 */
final class HealthTexts
{
    /**
     * The domain's health as a badge: [label, tone], tones as in App\ClientArea\Labels.
     *
     * @return array{0: string, 1: string}
     */
    public static function badge(?HealthSeverity $status): array
    {
        return match ($status) {
            null => [__('Not checked yet'), 'muted'],
            HealthSeverity::Ok, HealthSeverity::Info => [__('Healthy'), 'ok'],
            HealthSeverity::Unknown => [__('Partly checked'), 'muted'],
            HealthSeverity::Warn => [__('Needs attention'), 'busy'],
            HealthSeverity::Bad => [__('Problem'), 'bad'],
        };
    }

    /**
     * One finding's weight as a badge.
     *
     * @return array{0: string, 1: string}
     */
    public static function severity(HealthSeverity $severity): array
    {
        return match ($severity) {
            HealthSeverity::Ok => [__('OK'), 'ok'],
            HealthSeverity::Info => [__('Note'), 'muted'],
            HealthSeverity::Unknown => [__('Not checked'), 'muted'],
            HealthSeverity::Warn => [__('Warning'), 'busy'],
            HealthSeverity::Bad => [__('Problem'), 'bad'],
        };
    }

    public static function check(string $check): string
    {
        return match ($check) {
            'delegation' => __('Registry'),
            'nameservers' => __('Nameservers'),
            'dnssec' => 'DNSSEC',
            'web' => __('Website'),
            'tls' => __('Certificate'),
            'mail' => __('Email'),
            'expiry' => __('Registration'),
            default => __('Health check'),
        };
    }

    /**
     * The finding's title and, when there is more to say, what it means and what to do.
     *
     * @param  Domain|string  $domain  One of ours, or the name of any other (P70)
     * @return array{0: string, 1: string|null}
     */
    public static function text(Finding $finding, Domain|string $domain, bool $onNorthnameDns): array
    {
        $p = self::params($finding, $domain);

        return match ($finding->code) {
            'check.unavailable' => [__('The check couldn’t run'), __('Our own DNS lookups failed just now, so nothing about the domain could be told. It is checked again later.')],
            'check.demo' => [__('There is nothing to look at in a demo'), __('This domain exists only here. In a real shop its nameservers, DNSSEC, website, certificate and email are checked every night.')],

            'delegation.unknown' => [__('The registry’s nameservers didn’t answer'), __('The .:parent registry’s DNS couldn’t be reached just now, so the domain’s DNS wasn’t checked. It is checked again later.', $p)],
            'delegation.missing' => [__('The domain isn’t in the public DNS'), __('The .:parent registry doesn’t hand :domain to any nameservers, so its website and email don’t work. This happens while a domain has no nameservers, is on hold or is being deleted.', $p)],
            'delegation.mismatch' => [__('The public DNS uses other nameservers than the registry lists'), __('The registry lists :registry, but the .:parent zone hands the domain to :published. If you changed the nameservers just now, this corrects itself within a few hours; otherwise check them.', $p)],
            'delegation.changing' => [__('A nameserver change is on its way'), __('The registry lists :registry, and the .:parent zone still shows :published. It usually catches up within a few hours.', $p)],
            'delegation.single' => [__('Only one nameserver'), __('If :host stops answering, the domain disappears from the internet. Use at least two nameservers, preferably on different networks.', $p)],
            'delegation.ok' => [__('The registry hands the domain to :nameservers', $p), null],

            'nameservers.no_address' => [__(':host has no address', $p), __('The domain is handed to :host, but that name doesn’t resolve to an IP address, so nobody can ask it anything. Fix its address, or use other nameservers.', $p)],
            'nameservers.private_address' => [__(':host has a private address', $p), __(':address can’t be reached from the internet. Nameservers need public addresses.', $p)],
            'nameservers.unreachable' => [__(':host doesn’t answer at :address', $p), __('Resolvers that try it wait and may give up, so the domain works slowly or not at all for some visitors.')],
            'nameservers.lame' => [__(':host doesn’t answer for the domain', $p), __('It answered :status at :address instead of giving the domain’s records, so it doesn’t have the zone. Add the zone there, or stop using it as a nameserver.', $p)],
            'nameservers.out_of_sync' => [__('The nameservers disagree'), __('They serve different versions of the zone (:serials), so visitors may see different records until they catch up.', $p)],
            'nameservers.zone_differs' => [__('The zone lists other nameservers'), __('The zone names :zone as its nameservers, but the registry hands the domain to :delegation. Make them the same.', $p)],
            'nameservers.unknown' => [__('Not every nameserver could be checked'), __('The check ran out of time. It is checked again later.')],
            'nameservers.ok' => [trans_choice(':count nameserver answers|All :count nameservers answer and agree', (int) $p['count'], $p), null],

            'dnssec.ok' => [__('DNSSEC is on and valid'), null],
            'dnssec.off' => [__('DNSSEC is off'), $onNorthnameDns
                ? __('Switch it on on the DNS page: we sign the zone and publish its DS record at the registry for you.')
                : __('Your DNS host can sign the zone; then its DS record goes to the registry.')],
            'dnssec.not_published' => [__('The zone is signed, but the registry has no DS record'), __('Resolvers treat the domain as unsigned until its DS record is at the registry. On :brand DNS that happens by itself once our nameservers serve the key.')],
            'dnssec.ds_mismatch' => [__('The DS record doesn’t match the zone’s key'), __('The registry publishes a DS record (key :tags) that matches no key the zone has, so resolvers that check DNSSEC can’t reach the domain at all. Remove the wrong DS record, or publish the right one.', $p)],
            'dnssec.bogus' => [__('DNSSEC fails to validate'), __('Resolvers that check DNSSEC, such as Google’s and Cloudflare’s, refuse the domain’s answers, so for most people it doesn’t work. Usually the DS record at the registry doesn’t match the zone, or the zone’s signatures have expired.')],
            'dnssec.unknown' => [__('DNSSEC couldn’t be checked'), __('It is checked again later.')],

            'web.none' => [__('No website'), __(':domain and www.:domain don’t point anywhere. If the domain should have a site, a template sets up its records.', $p)],
            'web.apex_missing' => [__(':domain itself doesn’t point anywhere', $p), __('www.:domain works, but people who type just :domain find nothing.', $p)],
            'web.www_missing' => [__('www.:domain doesn’t point anywhere', $p), __('Many people type www. Point it at the same site, for example with a CNAME record to :domain.', $p)],
            'web.ok' => [__(':domain and www.:domain point at a website', $p), null],
            'web.forwarded' => [__(':domain sends its visitors to :target', $p), null],
            'web.parked' => [__(':domain shows a page of ours', $p), __('It has no website of its own. Forward it to one, or choose what the page says.')],
            'web.unknown' => [__('The website’s addresses couldn’t be checked'), __('It is checked again later.')],

            'tls.ok' => [__('The certificate of :host is valid until :date', $p), null],
            'tls.expiring' => [trans_choice('The certificate of :host expires in :count day|The certificate of :host expires in :count days', (int) $p['days'], ['count' => $p['days']] + $p), __('It is usually renewed automatically. If it isn’t, ask whoever hosts the site.')],
            'tls.expired' => [__('The certificate of :host expired on :date', $p), __('Browsers warn visitors away from the site. Whoever hosts it needs to renew the certificate.')],
            'tls.name_mismatch' => [__('The certificate of :host is for another name', $p), __('It covers :names, so browsers warn visitors. Whoever hosts the site needs a certificate that includes :host.', $p)],
            'tls.untrusted' => [__('Browsers don’t trust the certificate of :host', $p), __('It is self-signed, from an unknown authority, or sent without its chain. Whoever hosts the site needs a certificate from a public authority, such as Let’s Encrypt.')],
            'tls.none' => [__(':host has no HTTPS', $p), __('Nothing answers securely on port 443, so browsers mark the site as not secure.')],
            'tls.unknown' => [__('The certificate of :host couldn’t be checked', $p), __('It is checked again later.')],

            'mail.none' => [__('No email'), __('The domain has no mail servers, so it can’t receive email. If it isn’t meant to, the no-email records also stop others from sending email in its name.')],
            'mail.no_email' => [__('The domain takes no email, and says nobody sends in its name'), null],
            'mail.no_email_incomplete' => [__('The no-email records are incomplete'), __('The domain takes no email, but without SPF -all and a DMARC record others can still send email that seems to come from :domain.', $p)],
            'mail.mx_unresolvable' => [__('The mail server :host doesn’t resolve', $p), __('Email for :domain is handed to :host, which has no address, so senders can’t deliver it.', $p)],
            'mail.spf_missing' => [__('No SPF record'), __('SPF lists who may send email for :domain. Without it, the domain’s email is more likely to land in spam, and others can pretend to be you.', $p)],
            'mail.spf_multiple' => [__('More than one SPF record'), __('With :count of them, every SPF check fails. Merge them into one.', $p)],
            'mail.spf_invalid' => [__('The SPF record has a mistake'), __('“:term” isn’t valid in an SPF record, so receivers may ignore the whole record.', $p)],
            'mail.spf_allows_all' => [__('The SPF record lets anyone send'), __('It ends in +all, which says any server in the world may send email for :domain. Use ~all or -all.', $p)],
            'mail.spf_include_missing' => [__('The SPF record includes a domain that has none'), __('It includes :host, which has no SPF record, so receivers treat all of it as broken. Take that part out, or correct the name.', $p)],
            'mail.spf_lookups' => [__('The SPF record needs too many lookups'), __('Whoever checks it stops after 10 DNS lookups and treats it as broken, and this one needs at least :count. Take out senders you no longer use.', $p)],
            'mail.dmarc_missing' => [__('No DMARC record'), __('DMARC tells receivers what to do with email that fails SPF and DKIM, and sends you reports. Large mail providers expect it.')],
            'mail.dmarc_multiple' => [__('More than one DMARC record'), __('Receivers ignore DMARC altogether when there are :count of them. Keep one.', $p)],
            'mail.dmarc_invalid' => [__('The DMARC record has a mistake'), __('It needs to start with v=DMARC1 and say p=none, p=quarantine or p=reject.')],
            'mail.ok' => [__('Email records are in place'), __('Mail goes to :servers, with SPF and DMARC.', $p)],
            'mail.forwarded' => [__('Email to :domain is forwarded', $p), null],
            'mail.forward_empty' => [__('Email comes to us, but no address takes it'), __('The MX record of :domain leads to our mail server, and no address is set up there, so every message is refused. Add an address, or take the record out.', $p)],
            'mail.not_forwarded' => [__('The forwarded addresses get no email'), __('Addresses of :domain are set up to be forwarded, but no MX record leads to our mail server.', $p)],
            'mail.unknown' => [__('The email records couldn’t be checked'), __('It is checked again later.')],

            'expiry.ok' => [__('Registered until :date', $p), null],
            'expiry.soon' => [trans_choice('The domain expires in :count day|The domain expires in :count days', (int) $p['days'], ['count' => $p['days']] + $p), __('Renew it before :date, or it stops working and can be lost.', $p)],
            'expiry.expired' => [__('The domain expired on :date', $p), __('Renew it now: after the grace period it can be deleted, and anyone can register it.')],

            default => [$finding->code, null],
        };
    }

    /**
     * Where the finding is fixed: [label, address], or null when it isn't fixed here.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function fix(Finding $finding, Domain $domain, bool $onNorthnameDns): ?array
    {
        $page = route('account.domains.show', $domain);
        $dns = route('account.domains.dns', $domain);
        $template = fn (string $service): string => route('account.domains.dns.templates.show', [$domain, $service]);

        return match ($finding->code) {
            'delegation.missing', 'delegation.mismatch', 'delegation.single', 'nameservers.no_address', 'nameservers.private_address', 'nameservers.lame' => [__('Change the nameservers'), $page.'#nameservers-heading'],
            'dnssec.off' => $onNorthnameDns ? [__('DNSSEC settings'), $dns.'#dnssec-heading'] : null,
            'dnssec.not_published', 'dnssec.ds_mismatch', 'dnssec.bogus' => [__('DNSSEC settings'), $onNorthnameDns ? $dns.'#dnssec-heading' : $page.'#dnssec-heading'],
            'web.forwarded', 'web.parked' => [__('Web forwarding'), route('account.domains.web', $domain)],
            'mail.forwarded', 'mail.forward_empty', 'mail.not_forwarded' => [__('Email forwarding'), route('account.domains.email', $domain)],
            'web.none', 'web.apex_missing' => [__('Choose a website template'), route('account.domains.dns.templates', $domain)],
            'web.www_missing', 'mail.mx_unresolvable', 'mail.spf_multiple', 'mail.spf_invalid', 'mail.spf_allows_all', 'mail.spf_include_missing', 'mail.spf_lookups', 'mail.dmarc_multiple' => $onNorthnameDns ? [__('Open the DNS records'), $dns] : null,
            'mail.none', 'mail.no_email_incomplete' => [__('Use the no-email records'), $template('no-email')],
            'mail.spf_missing' => [__('Set up SPF'), $template('spf')],
            'mail.dmarc_missing', 'mail.dmarc_invalid' => [__('Set up DMARC'), $template('dmarc')],
            'expiry.soon', 'expiry.expired' => [__('Renew the domain'), $page.'#renew-heading'],
            default => null,
        };
    }

    /**
     * The finding's facts as they are written in the text: lists joined, dates in the reader's way.
     *
     * @return array<string, string>
     */
    private static function params(Finding $finding, Domain|string $domain): array
    {
        $params = ['domain' => LocaleFormat::domain($domain instanceof Domain ? $domain->name : $domain), 'count' => '0', 'days' => '0'];

        foreach ($finding->params as $key => $value) {
            $params[$key] = match (true) {
                is_array($value) => implode(', ', $value),
                $key === 'date' && is_string($value) => LocaleFormat::date(CarbonImmutable::parse($value)),
                default => (string) $value,
            };
        }

        return $params;
    }
}
