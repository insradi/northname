<?php

namespace App\Billing\Invoices;

use Illuminate\Support\Facades\DB;

/**
 * Gap-free numbers per series (P35). Finnish bookkeeping (and every tax authority) expects invoice numbers without
 * holes, so the number is handed out under a row lock inside the transaction that writes the invoice: if that
 * transaction rolls back, the number is given back with it.
 */
class NumberSequence
{
    /**
     * @return int The next number in the series
     */
    public function next(string $series): int
    {
        return DB::transaction(function () use ($series): int {
            $row = DB::table('number_sequences')->where('series', $series)->lockForUpdate()->first();

            if ($row === null) {
                DB::table('number_sequences')->insert([
                    'series' => $series,
                    'next_number' => 2,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                return 1;
            }

            $number = (int) $row->next_number;
            DB::table('number_sequences')->where('series', $series)->update([
                'next_number' => $number + 1,
                'updated_at' => now(),
            ]);

            return $number;
        });
    }

    /**
     * "NN-2026-000123": the series, the year the document is issued in, and the running number.
     */
    public function format(string $series, int $number): string
    {
        return sprintf('%s-%s-%06d', $series, now()->year, $number);
    }
}
