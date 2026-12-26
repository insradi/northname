<?php

namespace App\Billing\Vat;

use App\Enums\VatScheme;
use App\Models\Invoice;
use Illuminate\Support\Carbon;

/**
 * The quarterly One Stop Shop figures (P35): for each EU country sold to under OSS, the net amount, the rate and the
 * VAT to declare. Credit notes are subtracted in the quarter they were issued in.
 *
 * Only a summary, for the owner or an accountant to type into the OSS return; nothing is filed automatically.
 */
class OssReport
{
    /**
     * @return array{from: string, to: string, rows: list<array{country: string, rate_bp: int, net_cents: int, vat_cents: int, invoices: int}>, totals: array{net_cents: int, vat_cents: int}}
     */
    public function forQuarter(int $year, int $quarter): array
    {
        $from = Carbon::createFromDate($year, ($quarter - 1) * 3 + 1, 1)->startOfDay();
        $to = $from->copy()->addMonths(3)->subSecond();

        $rows = [];

        $invoices = Invoice::query()
            ->with(['lines', 'creditNotes'])
            ->where('vat_scheme', VatScheme::Oss->value)
            ->whereBetween('issued_at', [$from, $to])
            ->get();

        foreach ($invoices as $invoice) {
            $country = strtoupper((string) ($invoice->buyer['country'] ?? ''));
            $rateBp = (int) ($invoice->lines()->value('vat_rate_bp') ?? 0);
            $key = $country.':'.$rateBp;

            $rows[$key] ??= ['country' => $country, 'rate_bp' => $rateBp, 'net_cents' => 0, 'vat_cents' => 0, 'invoices' => 0];
            $rows[$key]['net_cents'] += $invoice->subtotal_cents;
            $rows[$key]['vat_cents'] += $invoice->vat_cents;
            $rows[$key]['invoices']++;
        }

        // Credit notes issued this quarter reduce the country they belong to, even if the invoice is older.
        $notes = Invoice::query()
            ->with('creditNotes')
            ->where('vat_scheme', VatScheme::Oss->value)
            ->whereHas('creditNotes', fn ($query) => $query->whereBetween('issued_at', [$from, $to]))
            ->get();

        foreach ($notes as $invoice) {
            $country = strtoupper((string) ($invoice->buyer['country'] ?? ''));
            $rateBp = (int) ($invoice->lines()->value('vat_rate_bp') ?? 0);
            $key = $country.':'.$rateBp;

            foreach ($invoice->creditNotes->whereBetween('issued_at', [$from, $to]) as $note) {
                $rows[$key] ??= ['country' => $country, 'rate_bp' => $rateBp, 'net_cents' => 0, 'vat_cents' => 0, 'invoices' => 0];
                $rows[$key]['net_cents'] -= $note->amount_cents;
                $rows[$key]['vat_cents'] -= $note->vat_cents;
            }
        }

        ksort($rows);
        $rows = array_values($rows);

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'rows' => $rows,
            'totals' => [
                'net_cents' => array_sum(array_column($rows, 'net_cents')),
                'vat_cents' => array_sum(array_column($rows, 'vat_cents')),
            ],
        ];
    }

    /**
     * The same figures as CSV, in euros, for the OSS return.
     */
    public function csv(int $year, int $quarter): string
    {
        $report = $this->forQuarter($year, $quarter);
        $lines = ['country;vat_rate_percent;net_eur;vat_eur;invoices'];

        foreach ($report['rows'] as $row) {
            $lines[] = sprintf(
                '%s;%s;%s;%s;%d',
                $row['country'],
                number_format($row['rate_bp'] / 100, 2, '.', ''),
                number_format($row['net_cents'] / 100, 2, '.', ''),
                number_format($row['vat_cents'] / 100, 2, '.', ''),
                $row['invoices'],
            );
        }

        $lines[] = sprintf(
            'TOTAL;;%s;%s;',
            number_format($report['totals']['net_cents'] / 100, 2, '.', ''),
            number_format($report['totals']['vat_cents'] / 100, 2, '.', ''),
        );

        return implode("\n", $lines)."\n";
    }
}
