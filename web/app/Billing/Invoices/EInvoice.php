<?php

namespace App\Billing\Invoices;

use App\Enums\VatScheme;
use App\Models\Invoice;
use App\Settings\Groups\BillingSettings;
use App\Support\Brand;
use DOMDocument;
use RuntimeException;

/**
 * E-invoices, optional and off by default (P35: Northname is not tailored to Finnish companies).
 *
 * Business customers who ask for one get the same invoice as a machine-readable file: **Finvoice 3.0**, which Finnish
 * operators take, and **Peppol BIS Billing 3.0 (UBL)**, which the rest of the EU takes. Both are built from the
 * invoice's own stored data. Sending them needs an operator or Peppol access point account; until the shop has one, the
 * files are generated and downloaded by staff.
 */
class EInvoice
{
    public const FINVOICE = 'finvoice';

    public const PEPPOL = 'peppol';

    public function __construct(private readonly BillingSettings $settings) {}

    /** @var list<string> */
    public const FORMATS = [self::FINVOICE, self::PEPPOL];

    public function enabled(): bool
    {
        return $this->settings->eInvoicingEnabled();
    }

    /**
     * An invoice can be delivered as an e-invoice when the switch is on and the customer gave an address for one.
     */
    public function deliverable(Invoice $invoice): bool
    {
        return $this->enabled() && ! blank($invoice->buyer['einvoice_address'] ?? null);
    }

    public function fileName(Invoice $invoice, string $format): string
    {
        return $invoice->full_number.'-'.$format.'.xml';
    }

    public function render(Invoice $invoice, string $format): string
    {
        return match ($format) {
            self::FINVOICE => $this->finvoice($invoice),
            self::PEPPOL => $this->peppol($invoice),
            default => throw new RuntimeException("Unknown e-invoice format {$format}."),
        };
    }

    private function finvoice(Invoice $invoice): string
    {
        $seller = $invoice->seller ?? [];
        $buyer = $invoice->buyer ?? [];
        $document = $this->document();

        $root = $document->createElement('Finvoice');
        $root->setAttribute('Version', '3.0');
        $document->appendChild($root);

        // Routing: who the operator hands the file to. The addresses come from Settings and from the customer.
        $transmission = $this->child($document, $root, 'MessageTransmissionDetails');
        $sender = $this->child($document, $transmission, 'MessageSenderDetails');
        $this->child($document, $sender, 'FromIdentifier', (string) $this->settings->eInvoiceAddress());
        $this->child($document, $sender, 'FromIntermediator', (string) $this->settings->eInvoiceOperator());
        $receiver = $this->child($document, $transmission, 'MessageReceiverDetails');
        $this->child($document, $receiver, 'ToIdentifier', (string) ($buyer['einvoice_address'] ?? ''));
        $this->child($document, $receiver, 'ToIntermediator', (string) ($buyer['einvoice_operator'] ?? ''));
        $message = $this->child($document, $transmission, 'MessageDetails');
        $this->child($document, $message, 'MessageIdentifier', (string) $invoice->full_number);
        $this->child($document, $message, 'MessageTimeStamp', ($invoice->issued_at ?? now())->toIso8601String());

        $sellerParty = $this->child($document, $root, 'SellerPartyDetails');
        $this->child($document, $sellerParty, 'SellerPartyIdentifier', (string) ($seller['business_id'] ?? $seller['vat_id'] ?? ''));
        $this->child($document, $sellerParty, 'SellerOrganisationName', (string) ($seller['name'] ?? ''));

        if (! blank($seller['vat_id'] ?? null)) {
            $this->child($document, $sellerParty, 'SellerOrganisationTaxCode', (string) $seller['vat_id']);
        }

        $sellerAddress = $this->child($document, $sellerParty, 'SellerPostalAddressDetails');
        $this->child($document, $sellerAddress, 'SellerStreetName', (string) ($seller['address'] ?? ''));
        $this->child($document, $sellerAddress, 'CountryCode', (string) ($seller['country'] ?? Brand::country()));

        $buyerParty = $this->child($document, $root, 'BuyerPartyDetails');
        $this->child($document, $buyerParty, 'BuyerPartyIdentifier', (string) ($buyer['vat_id'] ?? ''));
        $this->child($document, $buyerParty, 'BuyerOrganisationName', (string) ($buyer['organization'] ?? $buyer['name'] ?? ''));
        $buyerAddress = $this->child($document, $buyerParty, 'BuyerPostalAddressDetails');
        $this->child($document, $buyerAddress, 'BuyerStreetName', (string) ($buyer['address_line1'] ?? ''));
        $this->child($document, $buyerAddress, 'BuyerTownName', (string) ($buyer['city'] ?? ''));
        $this->child($document, $buyerAddress, 'BuyerPostCodeIdentifier', (string) ($buyer['postal_code'] ?? ''));
        $this->child($document, $buyerAddress, 'CountryCode', (string) ($buyer['country'] ?? ''));

        $details = $this->child($document, $root, 'InvoiceDetails');
        $this->child($document, $details, 'InvoiceTypeCode', 'INV01');
        $this->child($document, $details, 'InvoiceNumber', (string) $invoice->full_number);
        $this->child($document, $details, 'InvoiceDate', $invoice->issued_at?->format('Ymd') ?? '');
        $this->child($document, $details, 'InvoiceTotalVatExcludedAmount', $this->amount($invoice->subtotal_cents))
            ->setAttribute('AmountCurrencyIdentifier', $invoice->currency);
        $this->child($document, $details, 'InvoiceTotalVatAmount', $this->amount($invoice->vat_cents))
            ->setAttribute('AmountCurrencyIdentifier', $invoice->currency);
        $this->child($document, $details, 'InvoiceTotalVatIncludedAmount', $this->amount($invoice->total_cents))
            ->setAttribute('AmountCurrencyIdentifier', $invoice->currency);

        foreach ($invoice->lines as $line) {
            $row = $this->child($document, $root, 'InvoiceRow');
            $this->child($document, $row, 'ArticleName', $line->description);
            $this->child($document, $row, 'DeliveredQuantity', (string) $line->quantity);
            $this->child($document, $row, 'RowVatRatePercent', number_format($line->vat_rate_bp / 100, 2, '.', ''));
            $this->child($document, $row, 'RowVatExcludedAmount', $this->amount($line->unit_price_cents))
                ->setAttribute('AmountCurrencyIdentifier', $invoice->currency);
            $this->child($document, $row, 'RowAmount', $this->amount($line->total_cents))
                ->setAttribute('AmountCurrencyIdentifier', $invoice->currency);
        }

        return (string) $document->saveXML();
    }

    private function peppol(Invoice $invoice): string
    {
        $seller = $invoice->seller ?? [];
        $buyer = $invoice->buyer ?? [];
        $document = $this->document();

        $root = $document->createElementNS('urn:oasis:names:specification:ubl:schema:xsd:Invoice-2', 'Invoice');
        $root->setAttribute('xmlns:cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $root->setAttribute('xmlns:cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $document->appendChild($root);

        $this->child($document, $root, 'cbc:CustomizationID', 'urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0');
        $this->child($document, $root, 'cbc:ProfileID', 'urn:fdc:peppol.eu:2017:poacc:billing:01:1.0');
        $this->child($document, $root, 'cbc:ID', (string) $invoice->full_number);
        $this->child($document, $root, 'cbc:IssueDate', $invoice->issued_at?->toDateString() ?? '');
        $this->child($document, $root, 'cbc:InvoiceTypeCode', '380');
        $this->child($document, $root, 'cbc:DocumentCurrencyCode', (string) $invoice->currency);

        $supplier = $this->child($document, $root, 'cac:AccountingSupplierParty');
        $supplierParty = $this->child($document, $supplier, 'cac:Party');
        $this->endpoint($document, $supplierParty, $this->settings->peppolId());
        $this->child($document, $this->child($document, $supplierParty, 'cac:PartyName'), 'cbc:Name', (string) ($seller['name'] ?? ''));
        $supplierCountry = $this->child($document, $this->child($document, $supplierParty, 'cac:PostalAddress'), 'cac:Country');
        $this->child($document, $supplierCountry, 'cbc:IdentificationCode', (string) ($seller['country'] ?? Brand::country()));

        if (! blank($seller['vat_id'] ?? null)) {
            $sellerScheme = $this->child($document, $supplierParty, 'cac:PartyTaxScheme');
            $this->child($document, $sellerScheme, 'cbc:CompanyID', (string) $seller['vat_id']);
            $this->child($document, $this->child($document, $sellerScheme, 'cac:TaxScheme'), 'cbc:ID', 'VAT');
        }

        $legalEntity = $this->child($document, $supplierParty, 'cac:PartyLegalEntity');
        $this->child($document, $legalEntity, 'cbc:RegistrationName', (string) ($seller['name'] ?? ''));

        if (! blank($seller['business_id'] ?? null)) {
            $this->child($document, $legalEntity, 'cbc:CompanyID', (string) $seller['business_id']);
        }

        $customer = $this->child($document, $root, 'cac:AccountingCustomerParty');
        $customerParty = $this->child($document, $customer, 'cac:Party');
        $this->endpoint($document, $customerParty, isset($buyer['einvoice_address']) ? (string) $buyer['einvoice_address'] : null);
        $this->child($document, $this->child($document, $customerParty, 'cac:PartyName'), 'cbc:Name', (string) ($buyer['organization'] ?? $buyer['name'] ?? ''));
        $customerAddress = $this->child($document, $customerParty, 'cac:PostalAddress');
        $this->child($document, $customerAddress, 'cbc:StreetName', (string) ($buyer['address_line1'] ?? ''));
        $this->child($document, $customerAddress, 'cbc:CityName', (string) ($buyer['city'] ?? ''));
        $this->child($document, $customerAddress, 'cbc:PostalZone', (string) ($buyer['postal_code'] ?? ''));
        $this->child($document, $this->child($document, $customerAddress, 'cac:Country'), 'cbc:IdentificationCode', (string) ($buyer['country'] ?? ''));

        if (! empty($buyer['vat_id'])) {
            $scheme = $this->child($document, $customerParty, 'cac:PartyTaxScheme');
            $this->child($document, $scheme, 'cbc:CompanyID', (string) $buyer['vat_id']);
            $this->child($document, $this->child($document, $scheme, 'cac:TaxScheme'), 'cbc:ID', 'VAT');
        }

        $this->child(
            $document,
            $this->child($document, $customerParty, 'cac:PartyLegalEntity'),
            'cbc:RegistrationName',
            (string) ($buyer['organization'] ?? $buyer['name'] ?? ''),
        );

        // One tax subtotal: every line on a Northname invoice carries the same rate, decided once for the order.
        $rateBp = (int) ($invoice->lines()->value('vat_rate_bp') ?? 0);
        $taxTotal = $this->child($document, $root, 'cac:TaxTotal');
        $this->child($document, $taxTotal, 'cbc:TaxAmount', $this->amount($invoice->vat_cents))
            ->setAttribute('currencyID', $invoice->currency);
        $subtotal = $this->child($document, $taxTotal, 'cac:TaxSubtotal');
        $this->child($document, $subtotal, 'cbc:TaxableAmount', $this->amount($invoice->subtotal_cents))
            ->setAttribute('currencyID', $invoice->currency);
        $this->child($document, $subtotal, 'cbc:TaxAmount', $this->amount($invoice->vat_cents))
            ->setAttribute('currencyID', $invoice->currency);
        $category = $this->child($document, $subtotal, 'cac:TaxCategory');
        $this->child($document, $category, 'cbc:ID', $this->categoryCode($invoice));
        $this->child($document, $category, 'cbc:Percent', number_format($rateBp / 100, 2, '.', ''));

        if ($rateBp === 0) {
            $this->child($document, $category, 'cbc:TaxExemptionReason', (string) InvoiceIssuer::wordingFor($invoice->vat_scheme));
        }

        $this->child($document, $this->child($document, $category, 'cac:TaxScheme'), 'cbc:ID', 'VAT');

        $totals = $this->child($document, $root, 'cac:LegalMonetaryTotal');

        foreach ([
            'cbc:LineExtensionAmount' => $invoice->subtotal_cents,
            'cbc:TaxExclusiveAmount' => $invoice->subtotal_cents,
            'cbc:TaxInclusiveAmount' => $invoice->total_cents,
            'cbc:PayableAmount' => $invoice->total_cents,
        ] as $name => $cents) {
            $this->child($document, $totals, $name, $this->amount($cents))->setAttribute('currencyID', $invoice->currency);
        }

        foreach ($invoice->lines as $index => $line) {
            $row = $this->child($document, $root, 'cac:InvoiceLine');
            $this->child($document, $row, 'cbc:ID', (string) ($index + 1));
            $this->child($document, $row, 'cbc:InvoicedQuantity', (string) $line->quantity)->setAttribute('unitCode', 'C62');
            $this->child($document, $row, 'cbc:LineExtensionAmount', $this->amount($line->unit_price_cents))
                ->setAttribute('currencyID', $invoice->currency);
            $item = $this->child($document, $row, 'cac:Item');
            $this->child($document, $item, 'cbc:Name', $line->description);
            $category = $this->child($document, $item, 'cac:ClassifiedTaxCategory');
            $this->child($document, $category, 'cbc:ID', $this->categoryCode($invoice));
            $this->child($document, $category, 'cbc:Percent', number_format($line->vat_rate_bp / 100, 2, '.', ''));
            $this->child($document, $this->child($document, $category, 'cac:TaxScheme'), 'cbc:ID', 'VAT');
            $price = $this->child($document, $row, 'cac:Price');
            $this->child($document, $price, 'cbc:PriceAmount', $this->amount($line->unit_price_cents))
                ->setAttribute('currencyID', $invoice->currency);
        }

        return (string) $document->saveXML();
    }

    /**
     * The EN 16931 tax category behind the VAT decision: standard rate, reverse charge, exempt, or outside the scope.
     */
    private function categoryCode(Invoice $invoice): string
    {
        return match ($invoice->vat_scheme) {
            VatScheme::ReverseCharge => 'AE',
            VatScheme::NonEu => 'O',
            VatScheme::None => 'E',
            default => 'S',
        };
    }

    /**
     * A Peppol endpoint, written as "scheme:value" in Settings and in the customer's e-invoice address.
     */
    private function endpoint(DOMDocument $document, \DOMNode $party, ?string $identifier): void
    {
        if (blank($identifier)) {
            return;
        }

        [$scheme, $value] = str_contains((string) $identifier, ':')
            ? explode(':', (string) $identifier, 2)
            : ['0216', (string) $identifier];

        $this->child($document, $party, 'cbc:EndpointID', $value)->setAttribute('schemeID', $scheme);
    }

    private function document(): DOMDocument
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $document->formatOutput = true;

        return $document;
    }

    private function child(DOMDocument $document, \DOMNode $parent, string $name, ?string $value = null): \DOMElement
    {
        $element = $value === null ? $document->createElement($name) : $document->createElement($name, htmlspecialchars($value, ENT_XML1));
        $parent->appendChild($element);

        return $element;
    }

    private function amount(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
