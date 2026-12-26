<?php

namespace App\Dns\Templates;

use App\ClientArea\ClientAreaProblem;
use App\Enums\ApiErrorCode;

/**
 * A template can't be applied as asked (P63). `field` names the form field the problem belongs to ("host", or a
 * variable's name), so the page can show it there; null for the template as a whole.
 */
class TemplateProblem extends ClientAreaProblem
{
    public function __construct(string $message, public readonly ?string $field = null, ?ApiErrorCode $reason = null)
    {
        parent::__construct($message, $reason);
    }
}
