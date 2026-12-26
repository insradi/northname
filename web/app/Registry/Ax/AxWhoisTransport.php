<?php

namespace App\Registry\Ax;

use App\Registry\RegistryError;

/**
 * One whois query. Behind an interface so tests answer without a socket.
 */
interface AxWhoisTransport
{
    /**
     * @throws RegistryError When the service can't be reached or answers nothing
     */
    public function query(string $domain): string;
}
