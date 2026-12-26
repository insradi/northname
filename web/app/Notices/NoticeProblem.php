<?php

namespace App\Notices;

use RuntimeException;

/**
 * Why a notice can't leave, or can't be stopped (P56). For staff, so English like the admin.
 */
class NoticeProblem extends RuntimeException {}
