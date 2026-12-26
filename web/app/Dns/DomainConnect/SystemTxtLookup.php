<?php

namespace App\Dns\DomainConnect;

/**
 * TXT records through the server's own resolver.
 */
class SystemTxtLookup implements TxtLookup
{
    public function txt(string $name): array
    {
        $records = @dns_get_record($name, DNS_TXT);
        $texts = [];

        foreach (is_array($records) ? $records : [] as $record) {
            if (is_array($record['entries'] ?? null)) {
                $texts[] = implode('', array_filter($record['entries'], is_string(...)));
            } elseif (is_string($record['txt'] ?? null)) {
                $texts[] = $record['txt'];
            }
        }

        return $texts;
    }
}
