<?php

namespace App\Promotions;

use RuntimeException;

/**
 * Why a promo code can't be used (P71). The message is shown to the customer, in their language.
 */
class PromoProblem extends RuntimeException {}
