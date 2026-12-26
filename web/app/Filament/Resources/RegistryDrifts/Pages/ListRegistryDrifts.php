<?php

namespace App\Filament\Resources\RegistryDrifts\Pages;

use App\Enums\RegistryCheckStatus;
use App\Filament\Resources\RegistryDrifts\RegistryDriftResource;
use App\Models\RegistryCheck;
use App\Models\User;
use App\Registry\Reconciliation\RegistryReconciliation;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListRegistryDrifts extends ListRecords
{
    protected static string $resource = RegistryDriftResource::class;

    /**
     * The last full check of each registry, so staff can see the list is current and what couldn't be read.
     */
    public function getSubheading(): string
    {
        $lines = [];

        foreach (RegistryCheck::query()->where('source', '!=', RegistryCheck::POLL)->latest('id')->limit(50)->get()->unique(fn (RegistryCheck $check): string => $check->backend->value) as $check) {
            $when = $check->started_at?->toDateTimeString() ?? '?';
            $lines[] = RegistryReconciliation::registryName($check->backend).': '.match ($check->status) {
                RegistryCheckStatus::Running => "running since {$when}",
                RegistryCheckStatus::Failed => "failed {$when}",
                RegistryCheckStatus::Skipped => "not set up ({$when})",
                RegistryCheckStatus::Done => "{$when}, {$check->checked} checked, {$check->differences} new".($check->unreadable > 0 ? ", {$check->unreadable} unreadable" : ''),
            };
        }

        return $lines === [] ? 'No registry has been checked yet. The check runs every night at 01:30.' : 'Last checks — '.implode(' · ', $lines);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('checkRegistriesNow')
                ->label(__('Check all registries now'))
                ->icon(Heroicon::OutlinedArrowPath)
                ->requiresConfirmation()
                ->modalDescription(__('The same check as every night: each registry is asked about every domain :brand holds there. It runs in the background and can take a few minutes for Traficom and .ax.'))
                ->action(function (): void {
                    $user = Filament::auth()->user();
                    abort_unless($user instanceof User && $user->is_staff, 403);

                    $checks = app(RegistryReconciliation::class)->start(RegistryCheck::STAFF);

                    Notification::make()->success()
                        ->title(__(':count registry check(s) started. Differences appear here as they are found.', ['count' => count($checks)]))
                        ->send();
                }),
        ];
    }
}
