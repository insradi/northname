<?php

namespace App\Checkout;

use App\Enums\RegistryBackend;
use App\Legal\LegalDocuments;
use App\Models\Order;
use App\Support\Localization\Locales;
use Illuminate\Support\HtmlString;

/**
 * What a customer accepts for an order, per registry (config northname.checkout.agreements): the terms, and that we
 * start at once although that ends the right of withdrawal (P50). Each acceptance is stored with the document's version
 * and address (order_agreements), so it can be shown later what was agreed to.
 */
class Agreements
{
    /**
     * Asking us to start before the withdrawal period ends, and accepting that the right of withdrawal ends once the
     * work is done. Without it a consumer could withdraw from a registration that can't be undone (Consumer Protection
     * Act 6:15 and 6:16 §).
     */
    public const START_NOW = 'start_now';

    public function __construct(private readonly LegalDocuments $documents) {}

    /**
     * With no registries: what every order has, which is all that keeping a domain one already has needs.
     *
     * @param  list<RegistryBackend>  $backends
     * @return array<string, array{label: string, url: string, version: string, sentence: HtmlString}>
     */
    public function for(array $backends = []): array
    {
        $agreements = [];

        foreach (config()->array('northname.checkout.agreements') as $key => $definition) {
            if (! is_array($definition) || ! is_string($key)) {
                continue;
            }

            $appliesTo = $definition['applies_to'] ?? 'all';

            if ($appliesTo !== 'all' && ! in_array(RegistryBackend::tryFrom((string) $appliesTo), $backends, true)) {
                continue;
            }

            $document = isset($definition['document']) ? (string) $definition['document'] : null;
            $url = $document === null ? (string) ($definition['url'] ?? '') : self::url($document, $definition['section'] ?? null);

            $agreements[$key] = [
                'label' => self::label($key),
                'url' => $url,
                // Our own texts carry their version themselves (App\Legal\LegalDocuments).
                'version' => $document === null ? (string) ($definition['version'] ?? '') : $this->documents->version($document),
                'sentence' => $this->sentence($key, $url),
            ];
        }

        return $agreements;
    }

    /**
     * @param  array<string, array{label: string, url: string, version: string, sentence: HtmlString}>  $agreements
     */
    public function record(Order $order, array $agreements, ?string $ip): void
    {
        foreach ($agreements as $key => $agreement) {
            $order->agreements()->create([
                'key' => $key,
                'version' => $agreement['version'],
                'url' => $agreement['url'],
                'accepted_at' => now(),
                'ip_address' => $ip,
            ]);
        }
    }

    /**
     * Our own pages carry the language in the URL; outside a page request there is no default for it.
     */
    private static function url(string $document, mixed $section): string
    {
        $url = route(LegalDocuments::ROUTES[$document], ['locale' => Locales::supportedOrNull(app()->getLocale()) ?? Locales::default()]);

        return is_string($section) ? "{$url}#{$section}" : $url;
    }

    /**
     * What the customer ticks, with the document linked.
     */
    private function sentence(string $key, string $url): HtmlString
    {
        $link = fn (string $text): string => '<a href="'.e($url).'" target="_blank" rel="noopener">'.e($text).'</a>';

        return new HtmlString($key === self::START_NOW
            ? e(__('I ask you to register or move the domains at once, and I accept that my right of withdrawal ends when that is done.')).' '.$link(__('What this means'))
            : __('I accept :terms.', ['terms' => $link(self::label($key))]));
    }

    /**
     * What an agreement is called, as it stands in "I accept …".
     */
    public static function label(string $key): string
    {
        return match ($key) {
            'our_terms' => __(':brand’s terms of service'),
            'dynadot_terms' => __('the terms of Dynadot, the registrar for these endings'),
            'icann_registrant_rights' => __('ICANN’s registrants’ benefits and responsibilities'),
            'ovh_terms' => __('the terms of OVH, the registrar for these endings'),
            'traficom_fi' => __('Traficom’s domain name regulation for .fi domains'),
            'ax_regulation' => __('the domain name regulation for .ax domains'),
            self::START_NOW => __('that we start at once'),
            default => $key,
        };
    }
}
