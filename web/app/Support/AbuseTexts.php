<?php

namespace App\Support;

use App\Enums\AbuseCategory;

/**
 * Abuse categories in the reader's language (P48): the public form, the reporter's receipt and the holder's notice.
 * The admin uses AbuseCategory's own English labels.
 */
final class AbuseTexts
{
    public static function category(AbuseCategory $category): string
    {
        return match ($category) {
            AbuseCategory::Phishing => __('Phishing'),
            AbuseCategory::Malware => __('Malware'),
            AbuseCategory::Spam => __('Spam'),
            AbuseCategory::Csam => __('Child sexual abuse material'),
            AbuseCategory::Trademark => __('Trademark infringement'),
            AbuseCategory::Other => __('Other abuse'),
            AbuseCategory::DataRequest => __('Request for registration data'),
        };
    }

    /**
     * @return array<string, string> Value => label, in the order the form offers them
     */
    public static function categories(): array
    {
        $labels = [];

        foreach (AbuseCategory::cases() as $category) {
            $labels[$category->value] = self::category($category);
        }

        return $labels;
    }
}
