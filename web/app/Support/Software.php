<?php

namespace App\Support;

/**
 * Which version of the software this is (P76): the number `northname update` goes by, in the file VERSION. Only staff see it.
 */
final class Software
{
    public static function version(): string
    {
        $file = base_path('VERSION');

        return is_file($file) ? trim((string) file_get_contents($file)) : 'unknown';
    }
}
