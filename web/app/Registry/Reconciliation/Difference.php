<?php

namespace App\Registry\Reconciliation;

use App\Enums\DriftField;

/**
 * One field on which a registry and Northname disagree, with both values in a form that can be stored, compared and
 * applied (DriftDetector says which).
 */
final readonly class Difference
{
    public function __construct(
        public DriftField $field,
        public mixed $ours,
        public mixed $theirs,
    ) {}
}
