<?php

namespace App\Health\Dns;

/**
 * One record in a DNS answer (P64), as dig prints it: owner name in lower case without its final dot, the type, the
 * TTL and the data exactly as presented ("10 mail.example.com.", "\"v=spf1 -all\"").
 */
final readonly class DnsRecordLine
{
    public function __construct(
        public string $name,
        public string $type,
        public int $ttl,
        public string $data,
    ) {}
}
