<?php

namespace App\Backups;

use RuntimeException;

/**
 * Why a backup run can't be asked for or carried out right now (P04). Shown to staff as it is; never holds a
 * credential.
 */
class BackupProblem extends RuntimeException {}
