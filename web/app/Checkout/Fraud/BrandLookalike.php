<?php

namespace App\Checkout\Fraud;

use App\Settings\Groups\BillingSettings;

/**
 * Does this name imitate a well-known brand or bank (P47)?
 *
 * Phishing registrations are the ones that cost a registrar its reputation, and they are rarely exact matches:
 * they are the brand with a letter changed, a word bolted on, or a digit for a letter. So the label is compared
 * with a list staff keep (Admin → Settings → Billing) three ways — it contains the brand, it is one or two edits
 * away from it, or it looks like it once the usual letter-for-digit swaps are undone.
 *
 * **This only ever adds points.** A domain that legitimately contains a common word is meant to be waved through
 * by a person, which is why the outcome is a review and never a refusal.
 */
class BrandLookalike
{
    /** What phishers swap for what, undone before comparing. */
    private const CONFUSABLE = ['0' => 'o', '1' => 'l', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '8' => 'b', '$' => 's'];

    public function __construct(private readonly BillingSettings $settings) {}

    /**
     * The brand a name imitates, or null.
     */
    public function match(string $domain): ?string
    {
        $label = $this->label($domain);

        if ($label === '') {
            return null;
        }

        $normalised = $this->normalise($label);

        foreach ($this->settings->fraudBrandNames() as $brand) {
            $brand = mb_strtolower(trim($brand));

            if ($brand === '' || mb_strlen($brand) < 3) {
                continue;
            }

            if ($this->imitates($label, $normalised, $brand)) {
                return $brand;
            }
        }

        return null;
    }

    private function imitates(string $label, string $normalised, string $brand): bool
    {
        // The brand as a word inside the name: "paypal-secure-login".
        if (str_contains($label, $brand) || str_contains($normalised, $brand)) {
            return true;
        }

        // Close enough to be a typo of it, allowing more slack the longer the brand is.
        $allowed = mb_strlen($brand) >= 8 ? 2 : 1;

        foreach ([$label, $normalised] as $candidate) {
            if (abs(mb_strlen($candidate) - mb_strlen($brand)) <= $allowed && levenshtein($candidate, $brand) <= $allowed) {
                return true;
            }
        }

        return false;
    }

    /**
     * The name without its ending: "paypa1-login.com" → "paypa1-login".
     */
    private function label(string $domain): string
    {
        $label = mb_strtolower(trim($domain));
        $dot = mb_strpos($label, '.');

        return $dot === false ? $label : mb_substr($label, 0, $dot);
    }

    private function normalise(string $label): string
    {
        return str_replace(['-', '_'], '', strtr($label, self::CONFUSABLE));
    }
}
