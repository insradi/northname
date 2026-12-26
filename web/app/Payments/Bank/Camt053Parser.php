<?php

namespace App\Payments\Bank;

use App\Payments\RfReference;
use DOMDocument;
use DOMNode;
use DOMXPath;
use RuntimeException;

/**
 * Reads a camt.053 bank statement (P36).
 *
 * Banks ship several versions of the schema (camt.053.001.02 through .08) and some use a namespace prefix, so every
 * element is looked up by its local name. Nothing is fetched while parsing: no network, no external entities.
 *
 * @phpstan-type Entry array{bank_reference: string, amount_cents: int, currency: string, value_date: string|null, reference: string|null, payer_name: string|null, message: string|null}
 */
class Camt053Parser
{
    /**
     * @return array{statement_id: string|null, account_iban: string|null, currency: string, from_date: string|null, to_date: string|null, opening_balance_cents: int|null, closing_balance_cents: int|null, entries: list<Entry>}
     */
    public function parse(string $xml): array
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            throw new RuntimeException('That file is not readable XML.');
        }

        $xpath = new DOMXPath($document);
        $statement = $xpath->query('//*[local-name()="Stmt"]')->item(0);

        if ($statement === null) {
            throw new RuntimeException('That file has no camt.053 statement in it.');
        }

        $currency = $this->text($xpath, './/*[local-name()="Acct"]/*[local-name()="Ccy"]', $statement) ?? 'EUR';
        $entries = [];

        foreach ($xpath->query('.//*[local-name()="Ntry"]', $statement) as $index => $node) {
            $entries[] = $this->entry($xpath, $node, $index, $currency);
        }

        return [
            'statement_id' => $this->text($xpath, './*[local-name()="Id"]', $statement),
            'account_iban' => $this->text($xpath, './/*[local-name()="Acct"]//*[local-name()="IBAN"]', $statement),
            'currency' => strtoupper($currency),
            'from_date' => $this->date($this->text($xpath, './/*[local-name()="FrToDt"]/*[local-name()="FrDtTm"]', $statement)),
            'to_date' => $this->date($this->text($xpath, './/*[local-name()="FrToDt"]/*[local-name()="ToDtTm"]', $statement)),
            'opening_balance_cents' => $this->balance($xpath, $statement, ['OPBD', 'PRCD']),
            'closing_balance_cents' => $this->balance($xpath, $statement, ['CLBD']),
            'entries' => $entries,
        ];
    }

    /**
     * @return Entry
     */
    private function entry(DOMXPath $xpath, DOMNode $node, int $index, string $statementCurrency): array
    {
        $amount = (float) ($this->text($xpath, './*[local-name()="Amt"]', $node) ?? '0');
        $cents = (int) round($amount * 100);

        // Money leaving the account is kept as a negative amount, so a statement adds up the way the bank shows it.
        if (strtoupper((string) $this->text($xpath, './*[local-name()="CdtDbtInd"]', $node)) === 'DBIT') {
            $cents = -$cents;
        }

        $amountNode = $xpath->query('./*[local-name()="Amt"]', $node)->item(0);
        $currency = $amountNode instanceof \DOMElement ? $amountNode->getAttribute('Ccy') : '';

        return [
            // Without the bank's own ID for the line there is nothing to recognise it by later, so one is made up
            // from the statement's position. It still can't be booked twice: the settlement checks the reference.
            'bank_reference' => $this->text($xpath, './/*[local-name()="AcctSvcrRef"]', $node)
                ?? $this->text($xpath, './*[local-name()="NtryRef"]', $node)
                ?? 'line-'.($index + 1),
            'amount_cents' => $cents,
            'currency' => strtoupper($currency !== '' ? $currency : $statementCurrency),
            'value_date' => $this->date(
                $this->text($xpath, './/*[local-name()="ValDt"]/*[local-name()="Dt"]', $node)
                ?? $this->text($xpath, './/*[local-name()="BookgDt"]/*[local-name()="Dt"]', $node)
            ),
            'reference' => $this->reference($xpath, $node),
            'payer_name' => $this->text($xpath, './/*[local-name()="Dbtr"]/*[local-name()="Nm"]', $node),
            'message' => $this->text($xpath, './/*[local-name()="RmtInf"]/*[local-name()="Ustrd"]', $node),
        ];
    }

    /**
     * The creditor reference: the structured field if the bank sent one, otherwise anything reference-shaped in the
     * free-text message.
     */
    private function reference(DOMXPath $xpath, DOMNode $node): ?string
    {
        $structured = $this->text($xpath, './/*[local-name()="CdtrRefInf"]//*[local-name()="Ref"]', $node);

        if ($structured !== null) {
            return RfReference::normalize($structured);
        }

        // Some payers type the reference into the message instead. Spaces are how banks print it, so they go first.
        $message = preg_replace('/\s+/', '', strtoupper((string) $this->text($xpath, './/*[local-name()="RmtInf"]/*[local-name()="Ustrd"]', $node)));

        if (preg_match('/RF\d{6,22}/', (string) $message, $matches) === 1) {
            return $matches[0];
        }

        if (preg_match('/\d{4,20}/', (string) $message, $matches) === 1) {
            return $matches[0];
        }

        return null;
    }

    /**
     * @param  list<string>  $codes
     */
    private function balance(DOMXPath $xpath, DOMNode $statement, array $codes): ?int
    {
        foreach ($xpath->query('./*[local-name()="Bal"]', $statement) as $balance) {
            $code = strtoupper((string) $this->text($xpath, './/*[local-name()="Cd"]', $balance));

            if (! in_array($code, $codes, true)) {
                continue;
            }

            $cents = (int) round(((float) ($this->text($xpath, './*[local-name()="Amt"]', $balance) ?? '0')) * 100);

            return strtoupper((string) $this->text($xpath, './*[local-name()="CdtDbtInd"]', $balance)) === 'DBIT' ? -$cents : $cents;
        }

        return null;
    }

    private function date(?string $value): ?string
    {
        return $value === null ? null : substr(trim($value), 0, 10);
    }

    private function text(DOMXPath $xpath, string $query, ?DOMNode $context = null): ?string
    {
        $nodes = $context === null ? $xpath->query($query) : $xpath->query($query, $context);
        $value = $nodes === false ? null : $nodes->item(0)?->textContent;
        $value = $value === null ? null : trim($value);

        return $value === null || $value === '' ? null : $value;
    }
}
