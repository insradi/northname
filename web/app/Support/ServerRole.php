<?php

namespace App\Support;

/**
 * Which environment owns the server (P04). Production and staging run on one server, and what belongs to the server
 * as a whole has one owner: the environment that runs the app in production. That is production once its current
 * release is the app, staging until then. The owner's Settings → Backups drive the backups (the root timer asks it for
 * work), and it alone runs the server-wide monitoring checks, so nothing is backed up or alerted on twice.
 */
final class ServerRole
{
    public static function ownsServer(): bool
    {
        return app()->environment('production') || ! self::productionRunsApp();
    }

    public static function productionRunsApp(): bool
    {
        return is_file(config()->string('northname.server.production_artisan'));
    }

    /**
     * The environment whose settings the server's backups use.
     */
    public static function owner(): string
    {
        return self::productionRunsApp() ? 'production' : 'staging';
    }
}
