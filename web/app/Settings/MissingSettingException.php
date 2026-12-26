<?php

namespace App\Settings;

use RuntimeException;

/**
 * Thrown when code needs a setting that hasn't been entered. The message tells staff exactly where to set it.
 */
final class MissingSettingException extends RuntimeException
{
    public static function for(string $groupLabel, string $settingLabel): self
    {
        return new self(__(':setting is not set. Enter it in Admin → Settings → :group.', [
            'setting' => $settingLabel,
            'group' => $groupLabel,
        ]));
    }
}
