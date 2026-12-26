<?php

namespace App\Health;

/**
 * The email records the check of a domain found (P64), for showing them beside what was made of them (P70).
 */
final readonly class MailRecordsSeen
{
    /**
     * @param  list<string>  $servers  As the DNS has them: "10 mail.example.com."
     * @param  list<string>  $spf  Texts of the records that start with v=spf1
     * @param  list<string>  $dmarc  Texts of the records that start with v=DMARC1
     */
    public function __construct(
        public array $servers,
        public array $spf,
        public array $dmarc,
    ) {}
}
