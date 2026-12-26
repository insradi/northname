<?php

namespace App\Privacy\Rules;

use App\Api\Tokens\TokenUse;
use App\Privacy\IpAddress;
use App\Privacy\Period;
use App\Privacy\RetentionRule;
use Carbon\CarbonImmutable;

/**
 * The address a person came from: in the security log (with the browser's name), at sign-in, on the report and support
 * forms (P58), and with a token of the customer API (P74). After a while it is shortened to the network it belongs to.
 */
final class IpAddresses implements RetentionRule
{
    public function key(): string
    {
        return 'ip_addresses';
    }

    public function data(): string
    {
        return __('The internet address you used: in the security log, when you signed in, with your API tokens, and on the report and support forms');
    }

    public function period(): string
    {
        return __(':period, then shortened so it no longer points to you', ['period' => Period::months($this->months())]);
    }

    public function reason(): string
    {
        return __('Long enough to look into misuse of your account or of the forms.');
    }

    public function apply(CarbonImmutable $now): int
    {
        $before = $now->subMonths($this->months());

        return IpAddress::shortenOlder('audit_logs', 'ip', 'created_at', $before, ['user_agent'])
            + IpAddress::shortenOlder('users', 'last_login_ip', 'last_login_at', $before)
            + IpAddress::shortenOlder('abuse_reports', 'ip', 'created_at', $before)
            + IpAddress::shortenOlder('support_tickets', 'ip', 'created_at', $before)
            + IpAddress::shortenOlder('api_tokens', 'last_used_ip', 'last_used_at', $before)
            + TokenUse::forgetAddresses($before);
    }

    private function months(): int
    {
        return config()->integer('northname.retention.ip_months');
    }
}
