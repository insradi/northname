<?php

namespace App\Registry\Pipeline;

use App\Enums\DomainStatus;
use App\Enums\RegistryOperationType;
use App\Models\AuditLog;
use App\Models\Domain;
use App\Models\User;
use App\Support\Audit;
use Carbon\CarbonInterface;
use Filament\Notifications\Notification;

/**
 * Transfers finish at the registry, not here: `registry:poll-transfers` asks about every domain that is waiting,
 * once an hour. A transfer that has waited too long is flagged for staff, because the usual causes (the losing
 * registrar refusing, or a customer not approving) need a person.
 */
class TransferPoller
{
    public function __construct(private readonly OperationQueue $queue) {}

    /**
     * @return array{checked: int, stale: int}
     */
    public function poll(): array
    {
        $days = config()->integer('northname.registry.transfer_stale_days');
        $checked = 0;
        $stale = 0;

        $domains = Domain::query()
            ->where('status', DomainStatus::TransferPending->value)
            ->with('tld')
            ->get();

        foreach ($domains as $domain) {
            $tld = $domain->tld;

            if ($tld === null) {
                continue;
            }

            $this->queue->queue(
                $tld->backend,
                RegistryOperationType::TransferStatus,
                ['domain' => $domain->name],
                $domain,
                null,
                // One check an hour per domain, however often the poller runs.
                'transfer_poll:'.$domain->id.':'.now()->format('Y-m-d-H'),
            );
            $checked++;

            $waiting = $domain->getAttribute('updated_at');

            if ($waiting instanceof CarbonInterface && $waiting->lt(now()->subDays($days)) && $this->warn($domain, $days)) {
                $stale++;
            }
        }

        return ['checked' => $checked, 'stale' => $stale];
    }

    /**
     * Warns about one domain at most once a day.
     */
    private function warn(Domain $domain, int $days): bool
    {
        $alreadyWarned = AuditLog::query()
            ->where('event', 'registry.transfer_stale')
            ->where('created_at', '>=', now()->subDay())
            ->get()
            ->contains(function (AuditLog $log) use ($domain): bool {
                $context = $log->getAttribute('context');

                return is_array($context) && ($context['domain'] ?? null) === $domain->name;
            });

        if ($alreadyWarned) {
            return false;
        }

        Audit::record('registry.transfer_stale', null, ['domain' => $domain->name, 'days' => $days], $domain->account_id);

        $staff = User::query()->where('is_staff', true)->get();

        if ($staff->isNotEmpty()) {
            Notification::make()
                ->warning()
                ->title('A transfer has been waiting too long')
                ->body(sprintf('%s has been transferring for more than %d days. Check the order at the registry and with the customer.', $domain->name, $days))
                ->sendToDatabase($staff);
        }

        return true;
    }
}
