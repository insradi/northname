<?php

namespace App\Monitoring\Checks;

use App\Models\NodeStatus;
use App\Monitoring\BaseCheck;
use App\Monitoring\CheckResult;
use Illuminate\Support\Str;

/**
 * The worker's session with Traficom (P04), as its heartbeat reports it. Short gaps are normal (a new session every
 * 40 h, a refused login backs off 15 minutes), so staff hear only after `northname.monitoring.epp_error_minutes`.
 */
class EppConnection extends BaseCheck
{
    public function key(): string
    {
        return 'epp';
    }

    public function label(): string
    {
        return 'Traficom EPP connection';
    }

    public function applies(): bool
    {
        return config()->boolean('northname.node_api.in_use');
    }

    public function confirmMinutes(): int
    {
        return config()->integer('northname.monitoring.epp_error_minutes');
    }

    public function run(): CheckResult
    {
        $status = NodeStatus::current();

        if ($status === null || ! $status->isOnline()) {
            return CheckResult::unknown('Node isn’t reporting, so the EPP connection isn’t known (see "EPP worker on node").');
        }

        $where = $status->environment === null ? '' : ' ('.$status->environment.' registry)';

        if ($status->epp_connected) {
            return CheckResult::ok('Connected to Traficom'.$where.'.');
        }

        return CheckResult::failing('Not connected to Traficom'.$where.': '.Str::limit($status->epp_error ?? 'the worker gave no reason', 300));
    }
}
