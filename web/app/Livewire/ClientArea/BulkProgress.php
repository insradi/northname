<?php

namespace App\Livewire\ClientArea;

use App\Enums\BulkRunStatus;
use App\Models\BulkRun;
use App\Models\BulkRunItem;
use App\Models\User;
use App\Portfolio\BulkTexts;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * How far one thing for many domains has come (P66), domain by domain. The page asks again by itself while anything is on
 * its way.
 */
class BulkProgress extends Component
{
    /** After a quarter of an hour it leaves asking to the customer. */
    private const TRIES = 300;

    #[Locked]
    public string $run;

    #[Locked]
    public int $tries = 0;

    public function mount(BulkRun $bulkRun): void
    {
        $this->run = $bulkRun->uuid;
    }

    public function look(): void
    {
        $this->tries++;
    }

    public function render(): View
    {
        $run = BulkRun::query()->where('uuid', $this->run)->firstOrFail();
        $user = auth()->user();
        abort_unless($user instanceof User && $user->accounts()->whereKey($run->getAttribute('account_id'))->exists(), 404);

        $items = $run->items()->with(['registryOperation', 'domain', 'run'])->get();
        $over = $items->filter(fn (BulkRunItem $item): bool => BulkTexts::isOver($item))->count();
        $running = $run->status === BulkRunStatus::Running || ($run->status === BulkRunStatus::Finished && $over < $items->count());

        return view('livewire.client-area.bulk-progress', [
            'bulk' => $run,
            'items' => $items,
            'over' => $over,
            'refused' => $items->filter(fn (BulkRunItem $item): bool => BulkTexts::status($item)[1] === 'bad')->count(),
            'running' => $running,
            'asking' => $running && $this->tries < self::TRIES,
        ]);
    }
}
