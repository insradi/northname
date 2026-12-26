<?php

namespace App\Filament\Resources\MailLogs\Pages;

use App\Filament\Resources\MailLogs\MailLogResource;
use App\Mail\DeliveryRules;
use App\Settings\Groups\EmailSettings;
use Filament\Resources\Pages\ListRecords;

class ListMailLogs extends ListRecords
{
    protected static string $resource = MailLogResource::class;

    /**
     * How email leaves this environment, so a "held" or "logged" row isn't a surprise.
     */
    public function getSubheading(): string
    {
        $settings = app(EmailSettings::class);
        $delivery = $settings->mailer() === 'smtp' ? 'Delivery: SMTP' : 'Delivery: the log only, nothing is sent';

        if (! app(DeliveryRules::class)->restricted()) {
            return $delivery.'.';
        }

        $allowed = $settings->deliverOnlyTo();

        return $delivery.'. Only to: '.($allowed === [] ? 'nobody (Settings → Email → "Deliver only to" is empty)' : implode(', ', $allowed)).'; the rest is held.';
    }
}
