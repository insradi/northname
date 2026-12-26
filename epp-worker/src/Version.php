<?php

namespace Northname\EppWorker;

final class Version
{
    public const NUMBER = '0.27.0';

    /**
     * The version plus the commit the release was built from (CI writes REVISION next to bin/).
     */
    public static function full(): string
    {
        $file = dirname(__DIR__).'/REVISION';
        $revision = is_file($file) ? trim((string) file_get_contents($file)) : '';

        return $revision === '' ? self::NUMBER : self::NUMBER.'+'.substr($revision, 0, 12);
    }
}
