<?php

namespace App\Health\Tls;

/**
 * Looks at a website's certificate (P64): StreamTlsProbe connects for real; tests bind FakeTlsProbe.
 */
interface TlsProbe
{
    /**
     * The certificate $host presents at $address on port 443.
     */
    public function inspect(string $host, string $address): TlsResult;
}
