<?php

namespace App\Demo;

/**
 * Whether this copy of the shop is only for trying out (P76): DEMO=yes in infra/hosts.conf. A demo has a registry, a way to
 * pay and a mailbox of its own, all made up, and says so on every page. It is never on in production: the configuration
 * refuses it there, and so does this.
 */
final class Demo
{
    public static function on(): bool
    {
        return config('northname.demo.on') === true && ! app()->environment('production');
    }
}
