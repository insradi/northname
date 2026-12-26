<?php

namespace App\Registry\Data;

use App\Enums\DriftField;

/**
 * One domain as a registry reports it for reconciliation (P43), with what the registry actually told us: a field it
 * doesn't report is never compared, so a gap in the answer can't look like a difference.
 */
final readonly class DomainSnapshot
{
    /**
     * @param  list<DriftField>  $fields  What can be compared for this domain
     * @param  bool|null  $autoRenew  Whether the registry renews the domain on its own; null when it doesn't say
     */
    public function __construct(
        public DomainInfo $info,
        public array $fields,
        public ?bool $autoRenew = null,
    ) {}

    public function reports(DriftField $field): bool
    {
        return in_array($field, $this->fields, true);
    }
}
