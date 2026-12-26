<?php

namespace App\Legal;

use App\Support\Brand;
use App\Support\Localization\Locales;
use App\Support\Pdf;
use Illuminate\Support\Facades\View;

/**
 * The terms and the instructions on withdrawal as one PDF, attached to every order confirmation (P50). The law wants
 * them given in a form the customer can keep (Consumer Protection Act 6:13 §), and a link to a page isn't one.
 */
final class LegalPdf
{
    /** @var array<string, string> Made once per process: the same text goes to everyone. */
    private static array $rendered = [];

    public function __construct(private readonly LegalDocuments $documents) {}

    public function render(?string $locale = null): string
    {
        $locale = Locales::supportedOrNull($locale ?? app()->getLocale()) ?? Locales::default();
        $documents = [$this->documents->get('terms', $locale), $this->documents->get('refunds', $locale)];
        $key = hash('sha256', $locale.(LegalDocuments::reviewed() ? '' : ' draft').$documents[0]->html.$documents[1]->html);

        return self::$rendered[$key] ??= $this->pdf($documents, $locale);
    }

    public function fileName(): string
    {
        return Brand::fileName($this->documents->version('terms').'.pdf');
    }

    /**
     * @param  list<LegalDocument>  $documents
     */
    private function pdf(array $documents, string $locale): string
    {
        $previous = app()->getLocale();
        Locales::apply($locale);

        try {
            $html = View::make('legal.pdf', [
                'documents' => $documents,
                'logo' => resource_path('brand/invoice-logo.png'),
                'fonts' => resource_path('brand/fonts'),
            ])->render();
        } finally {
            Locales::apply($previous);
        }

        return Pdf::fromHtml($html);
    }
}
