<?php

namespace App\Registry\Ax;

use App\Registry\RegistryError;

/**
 * Whois is a plain TCP line protocol (RFC 3912): connect, send the name, read until the server closes.
 */
class SocketAxWhois implements AxWhoisTransport
{
    public function query(string $domain): string
    {
        $host = config()->string('northname.ax.whois_host');
        $port = config()->integer('northname.ax.whois_port');
        $timeout = config()->integer('northname.ax.whois_timeout_seconds');

        $handle = @fsockopen($host, $port, $errorNumber, $errorText, $timeout);

        if ($handle === false) {
            throw RegistryError::retryable(
                RegistryError::CONNECTION_FAILED,
                "The .ax whois service did not answer ({$errorText}).",
                60,
            );
        }

        stream_set_timeout($handle, $timeout);
        fwrite($handle, $domain."\r\n");

        $answer = '';
        while (! feof($handle)) {
            $chunk = fread($handle, 8192);

            if ($chunk === false || stream_get_meta_data($handle)['timed_out']) {
                break;
            }

            $answer .= $chunk;
        }

        fclose($handle);

        if (trim($answer) === '') {
            throw RegistryError::retryable(RegistryError::CONNECTION_FAILED, 'The .ax whois service answered nothing.', 60);
        }

        return $answer;
    }
}
