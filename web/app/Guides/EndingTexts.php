<?php

namespace App\Guides;

use App\Enums\RegistryBackend;
use App\Models\Tld;
use App\Privacy\Period;
use App\Support\Localization\Countries;
use App\Support\Localization\LocaleFormat;
use App\Whois\PrivacyTexts;

/**
 * What the page of an ending says about it (P70), in the reader's language: only what the catalogue and the app itself go
 * by. Where nobody has told the app something, the page is silent about it.
 */
final readonly class EndingTexts
{
    /** With its dot, as people read it. */
    public string $name;

    public function __construct(private Tld $tld)
    {
        $this->name = '.'.LocaleFormat::domain($tld->name);
    }

    /**
     * One sentence about what kind of ending it is; empty where there is nothing to tell apart.
     */
    public function summary(): string
    {
        $labels = explode('.', $this->tld->name);
        $last = (string) array_pop($labels);
        $country = self::country($last);

        return match (true) {
            $country !== null && $labels === [] => __(':ending is a country ending: :country.', ['ending' => $this->name, 'country' => $country]),
            $country !== null => __('Names ending in :ending are a level below the country ending :parent: :country.', ['ending' => $this->name, 'parent' => '.'.$last, 'country' => $country]),
            // uk.com, de.com, gb.net…: somebody's domain, under which they give out names.
            $labels !== [] => __('Names ending in :ending are given out by the company that owns the domain :domain, not by the registry of a country.', ['ending' => $this->name, 'domain' => ltrim($this->name, '.')]),
            default => '',
        };
    }

    /**
     * @param  list<int>  $years  The periods it can be registered for
     * @param  string|null  $who  Who can have one, where somebody has written it down
     * @return array<string, string> Heading => text
     */
    public function facts(array $years, int $axHours, ?string $who): array
    {
        return array_filter([
            __('Who can have one') => $who ?? $this->who(),
            __('For how long') => self::period($years),
            __('How soon it is yours') => match ($this->tld->backend) {
                RegistryBackend::AxManual => __('We register it by hand, usually within :time of your payment.', ['time' => Period::minutes($axHours * 60)]),
                RegistryBackend::FiEpp => __('Within minutes of your payment.'),
                default => __('Usually within minutes of your payment.'),
            },
            __('Characters') => $this->characters(),
            'DNSSEC' => match ($this->tld->supports_dnssec) {
                true => __('Yes. On our nameservers you switch it on with one button.'),
                // "No" in the catalogue may mean that nobody here has set it up yet, so nothing is said about the registry.
                false => __('Not offered here.'),
                null => '',
            },
            __('The public record (WHOIS)') => PrivacyTexts::ending($this->tld),
            'HTTPS' => in_array($this->tld->name, config()->array('northname.guides.https_only'), true)
                ? __('Browsers open :ending sites over HTTPS only, so a website needs a certificate from the start. Most web hosts set one up by themselves.', ['ending' => $this->name])
                : '',
            __('Registrar') => match ($this->tld->backend) {
                RegistryBackend::FiEpp, RegistryBackend::AxManual => __(':brand itself, directly at the registry.'),
                RegistryBackend::Ovh => __('OVHcloud. You deal with :brand.'),
                RegistryBackend::Dynadot => __('Dynadot, with :brand as its reseller. You deal with :brand.'),
            },
        ], fn (string $text): bool => $text !== '');
    }

    /**
     * What becomes of a name nobody renews, as far as the catalogue knows.
     *
     * @param  string|null  $restore  What getting it back from redemption costs, when it can be ordered
     * @return list<string>
     */
    public function afterExpiry(?string $restore): array
    {
        $grace = $this->tld->getAttribute('grace_period_days');
        $redemption = $this->tld->getAttribute('redemption_period_days');

        if (! is_numeric($grace) || ! is_numeric($redemption)) {
            return [__('How long an expired :ending name can still be saved isn’t certain, so renew it in time.', ['ending' => $this->name])];
        }

        $sentences = [(int) $grace > 0
            ? __('A name that has expired stops working, but for :time you can still renew it at the usual price.', ['time' => Period::days((int) $grace)])
            : __('A name that has expired stops working, and it can’t be renewed at the usual price any more.')];

        if ((int) $redemption > 0) {
            $sentences[] = $restore === null
                ? __('Then the registry keeps it for another :time, and only a restore, which costs much more than a renewal, brings it back.', ['time' => Period::days((int) $redemption)])
                : __('Then the registry keeps it for another :time, and only a restore brings it back. That costs :price, a year’s renewal included.', ['time' => Period::days((int) $redemption), 'price' => $restore]);
        }

        $sentences[] = __('After that anyone can register it.');

        return $sentences;
    }

    private function who(): string
    {
        $ownRules = $this->tld->backend === RegistryBackend::FiEpp || $this->tld->backend === RegistryBackend::AxManual;

        if ($ownRules || in_array($this->tld->name, config()->array('northname.guides.open_to_anyone'), true)) {
            return __('Anyone: people, companies and associations, wherever they are.');
        }

        $refused = __('If it refuses a name you have ordered, we put the price back on your account.');

        return preg_match('/(^|\.)[a-z]{2}$/', $this->tld->name) === 1
            ? __('The registry decides. Some countries want an address or a business there, so look at its rules before you order.').' '.$refused
            : __('The registry decides. Most of these endings are open to anyone, while some are for one profession, place or community.').' '.$refused;
    }

    private function characters(): string
    {
        // What our search offers. A registry may take more.
        $others = $this->tld->supports_idn ? mb_str_split((string) $this->tld->idn_characters) : [];

        return $others === []
            ? __('Here you can register names with the letters a–z, digits and hyphens.')
            : __('Here you can register names with the letters a–z, digits, hyphens, and :characters.', ['characters' => implode(', ', $others)]);
    }

    /**
     * "1 to 10 years at a time", "1, 3 or 5 years at a time".
     *
     * @param  list<int>  $years
     */
    private static function period(array $years): string
    {
        sort($years);

        if ($years === []) {
            return '';
        }

        $first = $years[0];
        $last = $years[count($years) - 1];

        return match (true) {
            count($years) === 1 => __(':years at a time.', ['years' => Period::years($first)]),
            $years === range($first, $last) => __(':first to :years at a time.', ['first' => $first, 'years' => Period::years($last)]),
            default => __(':list or :years at a time.', ['list' => implode(', ', array_slice($years, 0, -1)), 'years' => Period::years($last)]),
        };
    }

    /**
     * The country of a two-letter ending, or null when it isn't one.
     */
    private static function country(string $ending): ?string
    {
        if (preg_match('/^[a-z]{2}$/', $ending) !== 1) {
            return null;
        }

        // The United Kingdom's ending isn't its ISO code.
        $code = $ending === 'uk' ? 'GB' : strtoupper($ending);
        $name = Countries::name($code);

        return $name === $code ? null : $name;
    }
}
