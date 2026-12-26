<?php

namespace App\Whois;

use App\Enums\RegistryBackend;
use App\Models\Domain;
use App\Models\Tld;
use App\Support\Localization\LocaleFormat;

/**
 * How WHOIS privacy reads to customers (P67), and what each registry publishes where there is nothing to switch. The .fi and
 * .ax registries' own records and Traficom's and OVHcloud's pages were read on 2026-12-23.
 */
final class PrivacyTexts
{
    /**
     * @return array{0: string, 1: string} Label and badge tone
     */
    public static function status(Domain $domain): array
    {
        return match ($domain->whois_privacy) {
            true => [__('On'), 'ok'],
            false => [__('Off'), 'muted'],
            null => [__('Not known yet'), 'busy'],
        };
    }

    /**
     * What everyone can see now.
     */
    public static function about(Domain $domain): string
    {
        return match ($domain->whois_privacy) {
            true => __('The public record (WHOIS) shows nothing about the holder.'),
            false => __('Everyone can look up the holder’s name, address, email address and phone number in the public record (WHOIS).'),
            null => __('We don’t know yet whether the public record (WHOIS) shows the holder.'),
        };
    }

    /**
     * Why there is no switch for this ending.
     */
    public static function noSwitch(Tld $tld): string
    {
        $published = self::published($tld->backend);

        return match (true) {
            $published !== null => __('There is nothing to choose here.').' '.$published,
            $tld->supports_privacy === false => __('This ending doesn’t allow WHOIS privacy. Its registry decides what the public record shows, and that can be the holder’s name, address, email address and phone number.'),
            default => __('We don’t know yet whether this ending allows WHOIS privacy.'),
        };
    }

    /**
     * What the public record will say about whoever registers a name with this ending (P70). Empty while nobody has said.
     */
    public static function ending(Tld $tld): string
    {
        return self::published($tld->backend) ?? match ($tld->supports_privacy) {
            true => __('You decide whether it shows the holder. A person is hidden from the start, and that costs nothing.'),
            false => __('This ending doesn’t allow WHOIS privacy. Its registry decides what the public record shows, and that can be the holder’s name, address, email address and phone number.'),
            null => '',
        };
    }

    /**
     * What the public record says about the holders of the endings sold here, one sentence for each registry.
     *
     * @return list<string>
     */
    public static function whatIsPublished(): array
    {
        $sentences = [];

        // Those with rules of their own first, and then "the other endings".
        foreach ([RegistryBackend::FiEpp, RegistryBackend::AxManual, RegistryBackend::Ovh, RegistryBackend::Dynadot] as $backend) {
            if (Tld::query()->where('is_active', true)->where('backend', $backend->value)->exists()) {
                $sentences[] = self::published($backend) ?? __('For the other endings you choose whether the public record shows the holder, as far as the ending allows it.');
            }
        }

        return $sentences;
    }

    /**
     * The endings sold here that don't allow it, as people write them.
     *
     * @return list<string>
     */
    public static function endingsWithout(): array
    {
        return Tld::query()->where('is_active', true)->where('supports_privacy', false)->orderBy('name')->pluck('name')
            ->map(fn (mixed $name): string => '.'.LocaleFormat::domain((string) $name))
            ->values()
            ->all();
    }

    /**
     * What a registry with rules of its own publishes; null where it is the customer's choice.
     */
    private static function published(RegistryBackend $backend): ?string
    {
        return match ($backend) {
            RegistryBackend::FiEpp => __('The .fi registry publishes nothing about a private person. About an organisation it publishes the name, business ID and address.'),
            RegistryBackend::AxManual => __('The .ax registry publishes nothing about a private person. About an organisation it publishes the name, business ID, address, email address and phone number.'),
            RegistryBackend::Ovh => __('OVHcloud keeps the holder’s address, email address and phone number out of the public record by itself.'),
            RegistryBackend::Dynadot => null,
        };
    }
}
