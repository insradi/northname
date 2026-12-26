<?php

namespace Northname\EppWorker\Epp;

/**
 * How to reach one EPP server. Traficom authorises every request by account AND client certificate, and only from
 * the IP address registered on the account (EPP_interface.pdf §2.1).
 */
final readonly class TlsOptions
{
    public function __construct(
        public string $host,
        public int $port,
        public string $clientCert,
        public string $clientKey,
        public ?string $caFile = null,
        public int $timeoutSeconds = 30,
    ) {}
}
