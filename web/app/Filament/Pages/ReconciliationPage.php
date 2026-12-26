<?php

namespace App\Filament\Pages;

use App\Enums\ReconciliationStatus;
use App\Models\ReconciliationRun;
use App\Models\User;
use App\Payments\Reconciliation;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;

/**
 * What the gateways say against what Northname recorded (P36). `payments:reconcile` fills this daily; the button
 * runs the same check again for one day.
 */
class ReconciliationPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static ?int $navigationSort = 8;

    protected static ?string $slug = 'reconciliation';

    protected string $view = 'filament.pages.reconciliation';

    public static function getNavigationGroup(): ?string
    {
        return __('Billing');
    }

    public static function getNavigationLabel(): string
    {
        return __('Reconciliation');
    }

    public function getTitle(): string
    {
        return __('Reconciliation');
    }

    public static function getNavigationBadge(): ?string
    {
        $problems = ReconciliationRun::query()
            ->whereIn('status', [ReconciliationStatus::Differences->value, ReconciliationStatus::Failed->value])
            ->where('for_date', '>=', now()->subDays(30)->toDateString())
            ->count();

        return $problems === 0 ? null : (string) $problems;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    /**
     * @return Collection<int, ReconciliationRun>
     */
    public function runs(): Collection
    {
        return ReconciliationRun::query()
            ->orderByDesc('for_date')
            ->orderBy('gateway')
            ->limit(60)
            ->get();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('runNow')
                ->label(__('Check yesterday again'))
                ->icon(Heroicon::OutlinedArrowPath)
                ->action(function (): void {
                    $user = Filament::auth()->user();
                    abort_unless($user instanceof User && $user->is_staff, 403);

                    $runs = app(Reconciliation::class)->run(CarbonImmutable::yesterday());
                    $problems = array_filter($runs, fn (ReconciliationRun $run): bool => $run->status !== ReconciliationStatus::Balanced);

                    $notification = $problems === []
                        ? Notification::make()->success()->title(__('Everything matches.'))
                        : Notification::make()->warning()->title(__(':count gateway(s) need a look.', ['count' => count($problems)]));

                    $notification->send();
                }),
        ];
    }
}
