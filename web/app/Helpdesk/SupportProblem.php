<?php

namespace App\Helpdesk;

use RuntimeException;

/**
 * Why a support request can't take that step right now (P58). The message is shown as it is: to staff in the admin,
 * and, translated, to whoever sent the public form.
 */
class SupportProblem extends RuntimeException {}
