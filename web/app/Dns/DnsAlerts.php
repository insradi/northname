<?php

namespace App\Dns;

use App\Models\User;
use Filament\Notifications\Notification;

/**
 * Tells staff in the admin panel when DNS hosting needs a person (P41): a zone the provider keeps refusing, a DS
 * record a registry didn't take, a key the nameservers don't serve. The admin panel is English.
 */
class DnsAlerts
{
    public function tellStaff(string $title, string $body): void
    {
        $staff = User::query()->where('is_staff', true)->get();

        if ($staff->isNotEmpty()) {
            Notification::make()->danger()->title($title)->body($body)->sendToDatabase($staff);
        }
    }
}
