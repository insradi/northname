<?php

namespace App\Console\Commands;

use App\Monitoring\MonitoringAlerts;
use Illuminate\Console\Command;

/**
 * A test alert (P04) to Settings → Email → "Monitoring alerts to" and the owners' admin notifications, so staff know
 * alerts reach them. Also on Admin → System → Monitoring.
 */
class MonitorTestAlert extends Command
{
    protected $signature = 'monitor:test-alert';

    protected $description = 'Send a test monitoring alert to the alert addresses and the owners in the admin';

    public function handle(MonitoringAlerts $alerts): int
    {
        $sent = $alerts->test(null);

        if ($sent === 0) {
            $this->warn('No address in Settings → Email → "Monitoring alerts to": only the owners\' admin notifications got it.');

            return self::FAILURE;
        }

        $this->info("Sent to {$sent} address(es); see Admin → Email → Mail log for what the mail server said.");

        return self::SUCCESS;
    }
}
