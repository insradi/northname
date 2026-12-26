<?php

namespace App\Observers;

use App\Enums\OwnRenewalSource;
use App\Models\OwnRenewal;
use App\Models\User;
use App\Support\Audit;

/**
 * Audits what staff enter in "Our renewals" (P55). Detected rows change with every check and aren't audited.
 */
class OwnRenewalObserver
{
    public function created(OwnRenewal $renewal): void
    {
        $this->record('own_renewal.created', $renewal);
    }

    public function updated(OwnRenewal $renewal): void
    {
        $this->record('own_renewal.updated', $renewal, array_keys($renewal->getChanges()));
    }

    public function deleted(OwnRenewal $renewal): void
    {
        $this->record('own_renewal.deleted', $renewal);
    }

    /**
     * @param  list<string>  $changed
     */
    private function record(string $event, OwnRenewal $renewal, array $changed = []): void
    {
        if ($renewal->source !== OwnRenewalSource::Staff) {
            return;
        }

        $user = auth()->user();

        Audit::record($event, $user instanceof User ? $user : null, array_filter([
            'renewal' => $renewal->getKey(),
            'title' => $renewal->getAttribute('title'),
            'changed' => array_values(array_diff($changed, ['updated_at'])),
        ]));
    }
}
