<?php

namespace App\Node;

use App\Models\User;
use Carbon\CarbonInterface;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Log;

/**
 * Admin alerts about the EPP worker, shown in the Filament panel's notifications. Monitoring emails the same news
 * (P04: App\Monitoring\Checks\NodeHeartbeat and EppConnection).
 */
class NodeAlerts
{
    public function offline(CarbonInterface $lastHeartbeat): void
    {
        Log::error('EPP worker on node is offline.', ['last_heartbeat_at' => $lastHeartbeat->toIso8601String()]);

        $this->notifyStaff(
            Notification::make()
                ->danger()
                ->title(__('EPP worker on node is offline'))
                ->body(__('No heartbeat since :time. .fi registry operations wait until it is back.', ['time' => $lastHeartbeat->toDateTimeString()])),
        );
    }

    public function backOnline(): void
    {
        Log::info('EPP worker on node is back online.');

        $this->notifyStaff(
            Notification::make()
                ->success()
                ->title(__('EPP worker on node is back online')),
        );
    }

    public function keyChanged(): void
    {
        Log::warning('EPP worker on node reported a new encryption key; secrets must be sent again.');

        $this->notifyStaff(
            Notification::make()
                ->warning()
                ->title(__('EPP worker on node has a new encryption key'))
                ->body(__('Enter the Traficom EPP password again in Settings → Registries.')),
        );
    }

    private function notifyStaff(Notification $notification): void
    {
        $staff = User::query()->where('is_staff', true)->get();

        if ($staff->isNotEmpty()) {
            $notification->sendToDatabase($staff);
        }
    }
}
