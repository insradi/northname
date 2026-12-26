<?php

namespace App\Jobs;

use App\Enums\RegistryCheckStatus;
use App\Models\RegistryCheck;
use App\Registry\Reconciliation\RegistryReconciliation;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * One stretch of a reconciliation run (P43): asks the registry about these domains for as long as
 * `northname.reconciliation.budget_seconds` allows, and hands what is left to the next job, one after another, so the
 * registry is never asked twice at once. The last job ends the run. A run that breaks is recorded as failed, never as
 * finding nothing.
 */
class ReconcileRegistry implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 58;

    /**
     * @param  list<string>  $names
     * @param  bool  $wholeAccount  The first job of a full run also compares the registry's whole account
     */
    public function __construct(public int $checkId, public array $names, public bool $wholeAccount = false) {}

    public function handle(RegistryReconciliation $reconciliation): void
    {
        $check = RegistryCheck::query()->find($this->checkId);

        if (! $check instanceof RegistryCheck || $check->status !== RegistryCheckStatus::Running) {
            return;
        }

        $rest = $reconciliation->process($check, $this->names, $this->wholeAccount);

        if ($check->refresh()->status !== RegistryCheckStatus::Running) {
            return;
        }

        if ($rest !== []) {
            self::dispatch($this->checkId, $rest, false);

            return;
        }

        $reconciliation->finish($check);
    }

    /**
     * Anything unexpected (a bug, the job's time running out) still closes the run, so it never looks like a clean one.
     */
    public function failed(?Throwable $exception): void
    {
        $check = RegistryCheck::query()->find($this->checkId);

        if ($check instanceof RegistryCheck && $check->status === RegistryCheckStatus::Running) {
            app(RegistryReconciliation::class)->finish($check, RegistryCheckStatus::Failed, 'The check stopped unexpectedly'.($exception === null ? '.' : ': '.$exception::class.'.'));
        }
    }
}
