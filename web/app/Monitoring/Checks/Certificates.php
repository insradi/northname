<?php

namespace App\Monitoring\Checks;

use App\Enums\OwnRenewalCategory;
use App\Models\OwnRenewal;
use App\Monitoring\BaseCheck;
use App\Monitoring\CheckResult;

/**
 * Certificates and DNSSEC signatures close to expiry (P04), from the dates Admin → Our renewals reads every day (P55):
 * the TLS certificates (certbot renews them 30 days ahead, so 14 left means it is failing), the EPP client
 * certificates (renewed by hand, 30 days' notice) and the signatures ns1 and ns2 serve.
 */
class Certificates extends BaseCheck
{
    public function key(): string
    {
        return 'certificates';
    }

    public function label(): string
    {
        return 'Certificates and DNSSEC signatures';
    }

    public function serverWide(): bool
    {
        return true;
    }

    public function remindHours(): int
    {
        return 24;
    }

    public function run(): CheckResult
    {
        $limits = [
            OwnRenewalCategory::TlsCertificate->value => config()->integer('northname.monitoring.certificate_days'),
            OwnRenewalCategory::EppCertificate->value => config()->integer('northname.monitoring.epp_certificate_days'),
            OwnRenewalCategory::Dnssec->value => config()->integer('northname.monitoring.signature_days'),
        ];

        $rows = OwnRenewal::query()
            ->whereNotNull('detector_key')
            ->whereIn('category', array_keys($limits))
            ->orderBy('due_on')
            ->get();

        if ($rows->isEmpty()) {
            return CheckResult::unknown('Nothing read yet: own-renewals:check (daily) fills Admin → Our renewals.');
        }

        $soon = [];
        $unread = [];
        $nearest = null;

        foreach ($rows as $row) {
            $days = $row->daysLeft();
            $title = (string) $row->getAttribute('title');

            if ($days === null) {
                $unread[] = $title.($row->problem === null ? '' : ': '.$row->problem);

                continue;
            }

            if ($days < ($limits[$row->category->value] ?? 0)) {
                $soon[] = $title.($days < 0 ? ' expired '.abs($days).' days ago' : ": {$days} days left");
            } elseif ($row->problem !== null) {
                $unread[] = $title.': '.$row->problem;
            }

            $nearest ??= "{$title}, {$days} days";
        }

        if ($soon !== []) {
            return CheckResult::failing(implode('; ', $soon).'. Admin → Our renewals has what to do.');
        }

        if ($unread !== []) {
            return CheckResult::warning('Couldn’t be read: '.implode('; ', $unread).'.');
        }

        return CheckResult::ok('Nothing expires soon; the nearest: '.($nearest ?? 'none').'.');
    }
}
