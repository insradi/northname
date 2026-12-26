<?php

namespace App\Support\Localization;

use App\Support\Brand;
use Illuminate\Translation\Translator;

/**
 * Laravel's translator, which also knows what the shop is called (P75): `:brand` in any text becomes its name, so no
 * call has to pass it and no translation has a name written into it.
 */
final class BrandTranslator extends Translator
{
    /** The language a text was asked for in, while it is being put together. */
    private ?string $asked = null;

    public static function from(Translator $translator): self
    {
        $branded = new self($translator->getLoader(), $translator->getLocale());
        $branded->setFallback($translator->getFallback());

        return $branded;
    }

    /**
     * @param  string  $key
     * @param  array<array-key, mixed>  $replace
     * @param  string|null  $locale
     * @param  bool  $fallback
     * @return string|array<array-key, mixed>
     */
    public function get($key, array $replace = [], $locale = null, $fallback = true)
    {
        $this->asked = $locale;

        try {
            return parent::get($key, $replace, $locale, $fallback);
        } finally {
            $this->asked = null;
        }
    }

    /**
     * @param  string  $line
     * @param  array<array-key, mixed>  $replace
     * @return string
     */
    protected function makeReplacements($line, array $replace)
    {
        return parent::makeReplacements(Brand::inText($line, $this->asked ?? $this->getLocale()), $replace);
    }
}
