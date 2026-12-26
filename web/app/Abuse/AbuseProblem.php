<?php

namespace App\Abuse;

use RuntimeException;

/**
 * Why staff can't do that to an abuse report or domain right now (P48). The message is shown to staff as it is.
 */
class AbuseProblem extends RuntimeException {}
