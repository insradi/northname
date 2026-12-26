<?php

namespace App\Console\Commands;

use App\Checkout\Fraud\IpCountries;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Loads the IP-to-country ranges fraud screening uses (P47).
 *
 * The file is a plain CSV of `start,end,country`, which is how DB-IP publishes its **IP to Country Lite** database
 * (CC BY 4.0, a fresh file every month, no account needed). Keeping the data here is the whole point: a customer's
 * address is never sent to a lookup service to find out where they are.
 *
 * The table is replaced in one transaction, so a half-finished import never leaves screening guessing.
 */
class ImportIpCountries extends Command
{
    protected $signature = 'geoip:import
                            {file : A CSV of start_ip,end_ip,country_code}
                            {--chunk=2000 : Rows per insert}';

    protected $description = 'Import IP-to-country ranges for fraud screening from a CSV file';

    public function handle(): int
    {
        $path = (string) $this->argument('file');

        if (! File::isFile($path)) {
            $this->error("No such file: {$path}");

            return self::FAILURE;
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            $this->error("Could not open {$path}.");

            return self::FAILURE;
        }

        $chunk = max(100, (int) $this->option('chunk'));
        $rows = [];
        $imported = 0;
        $skipped = 0;

        DB::beginTransaction();

        try {
            // `delete`, not `truncate`: MariaDB commits the open transaction as soon as it sees a TRUNCATE, which
            // would leave screening with an empty table if the import then failed half way.
            DB::table('ip_country_ranges')->delete();

            while (($line = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                $row = $this->row($line);

                if ($row === null) {
                    $skipped++;

                    continue;
                }

                $rows[] = $row;

                if (count($rows) >= $chunk) {
                    DB::table('ip_country_ranges')->insert($rows);
                    $imported += count($rows);
                    $rows = [];
                }
            }

            if ($rows !== []) {
                DB::table('ip_country_ranges')->insert($rows);
                $imported += count($rows);
            }

            DB::commit();
        } catch (\Throwable $exception) {
            DB::rollBack();
            fclose($handle);

            $this->error('Nothing was imported: '.$exception->getMessage());

            return self::FAILURE;
        }

        fclose($handle);

        $this->info(sprintf('%d range(s) imported, %d line(s) skipped.', $imported, $skipped));

        return $imported > 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array<int, string|null>  $line
     * @return array{start_ip: string, end_ip: string, country_code: string}|null
     */
    private function row(array $line): ?array
    {
        $start = IpCountries::pack((string) ($line[0] ?? ''));
        $end = IpCountries::pack((string) ($line[1] ?? ''));
        $country = strtoupper(trim((string) ($line[2] ?? '')));

        if ($start === null || $end === null || preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            return null;
        }

        return ['start_ip' => $start, 'end_ip' => $end, 'country_code' => $country];
    }
}
