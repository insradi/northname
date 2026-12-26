<?php

namespace App\NameWatch;

use RuntimeException;

/**
 * A source couldn't say anything about a watched name this time (P65). The message tells staff why; the customer keeps
 * seeing what the last good look saw.
 */
final class NothingLearned extends RuntimeException {}
