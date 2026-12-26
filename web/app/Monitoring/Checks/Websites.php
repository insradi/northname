<?php

namespace App\Monitoring\Checks;

use App\Monitoring\BaseCheck;
use App\Monitoring\CheckResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * The websites over HTTPS (P04), asked from server at each address in `northname.monitoring.websites`: nginx, the
 * certificate and PHP answer, or this fails. What visitors elsewhere see is for whoever looks from outside (OutsideWatch).
 */
class Websites extends BaseCheck
{
    public function key(): string
    {
        return 'websites';
    }

    public function label(): string
    {
        return 'Websites over HTTPS';
    }

    public function serverWide(): bool
    {
        return true;
    }

    public function confirmMinutes(): int
    {
        return 10;
    }

    public function run(): CheckResult
    {
        $timeout = config()->integer('northname.monitoring.timeout_seconds');
        $failed = [];
        $asked = 0;

        foreach (config()->array('northname.monitoring.websites') as $url => $addresses) {
            $url = (string) $url;
            $host = (string) parse_url($url, PHP_URL_HOST);
            $port = parse_url($url, PHP_URL_PORT);
            // Without a domain there is no certificate, and the shop is asked over HTTP (P76).
            $port = is_int($port) ? $port : (str_starts_with($url, 'http://') ? 80 : 443);

            foreach ((array) $addresses as $address) {
                $address = (string) $address;
                $asked++;
                $where = $host.' at '.$address;

                try {
                    $response = Http::withOptions(['curl' => [CURLOPT_RESOLVE => [$host.':'.$port.':'.(str_contains($address, ':') ? "[{$address}]" : $address)]]])
                        ->connectTimeout($timeout)
                        ->timeout($timeout)
                        ->withoutRedirecting()
                        ->get($url);

                    if ($response->status() !== 200) {
                        $failed[] = $where.' answered HTTP '.$response->status();
                    }
                } catch (ConnectionException $error) {
                    $failed[] = $where.': '.Str::of($error->getMessage())->before(' (see ')->limit(160);
                }
            }
        }

        if ($failed !== []) {
            return CheckResult::failing(implode('; ', $failed).'.');
        }

        return CheckResult::ok("All {$asked} answered 200 within {$timeout} s.");
    }
}
