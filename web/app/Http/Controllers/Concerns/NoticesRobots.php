<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;

/**
 * Public forms without a captcha: a hidden field only robots fill ("website"), and a form sent faster than a person can
 * type ("started", the time it was shown, encrypted). A robot is thanked like everyone else, and nothing is done.
 */
trait NoticesRobots
{
    private function looksAutomated(Request $request, int $minSeconds): bool
    {
        if (trim((string) $request->input('website', '')) !== '') {
            return true;
        }

        try {
            $started = (int) decrypt((string) $request->input('started', ''));
        } catch (DecryptException) {
            return true;
        }

        return now()->getTimestamp() - $started < $minSeconds;
    }
}
