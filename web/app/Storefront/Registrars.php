<?php

namespace App\Storefront;

use App\Enums\RegistryBackend;
use App\Models\Tld;

/**
 * Who registers what, as customers are told (P75). A shop is the registrar itself only for the endings it sells through
 * the .fi registry's EPP or the .ax forms, and only while it sells them; without them it is nobody's registrar, and
 * must not say it is.
 */
final class Registrars
{
    /**
     * The endings the shop is the registrar for, without the dot.
     *
     * @return list<string>
     */
    public static function direct(): array
    {
        return self::endings(RegistryBackend::FiEpp, RegistryBackend::AxManual);
    }

    /**
     * ".fi and .ax", in the reader's language; null when there are none.
     */
    public static function directText(): ?string
    {
        return self::listed(self::direct());
    }

    /**
     * Who the registrar is for each ending sold here, and where the holder's details go.
     *
     * @return list<string>
     */
    public static function whoGetsTheDetails(): array
    {
        $ovh = self::listed(self::endings(RegistryBackend::Ovh));

        return array_values(array_filter([
            self::endings(RegistryBackend::FiEpp) === [] ? null : __('For .fi, :brand is the registrar and sends the holder’s details to the registry, Traficom.'),
            self::endings(RegistryBackend::AxManual) === [] ? null : __('For .ax, :brand is the registrar and sends the holder’s details to the registry, the Government of Åland.'),
            $ovh === null ? null : __('For :endings the registrar is OVHcloud, which passes the details on to the registry.', ['endings' => $ovh]),
            self::endings(RegistryBackend::Dynadot) === [] ? null : __('For the other endings the registrar is Dynadot, with :brand as its reseller. It passes the details on to each ending’s registry.'),
        ]));
    }

    /**
     * The endings sold through these registries. Dynadot sells hundreds, so ask only whether there are any.
     *
     * @return list<string>
     */
    private static function endings(RegistryBackend ...$backends): array
    {
        return Tld::query()
            ->where('is_active', true)
            ->whereIn('backend', $backends)
            ->orderByDesc('backend')
            ->orderBy('name')
            ->limit(20)
            ->pluck('name')
            ->map(fn (mixed $name): string => (string) $name)
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $endings
     */
    private static function listed(array $endings): ?string
    {
        $dotted = array_map(fn (string $ending): string => '.'.$ending, $endings);
        $last = array_pop($dotted);

        return $dotted === [] ? $last : __(':list and :last', ['list' => implode(', ', $dotted), 'last' => $last]);
    }
}
