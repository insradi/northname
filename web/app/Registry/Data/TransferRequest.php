<?php

namespace App\Registry\Data;

use SensitiveParameter;

final readonly class TransferRequest
{
    public function __construct(
        public string $domain,
        #[SensitiveParameter] public string $authCode,
        public int $years = 1,
        public ?ContactSet $contacts = null,
    ) {}

    /**
     * Keeps the auth code out of dumps and debug output.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['domain' => $this->domain, 'authCode' => '[hidden]', 'years' => $this->years];
    }
}
