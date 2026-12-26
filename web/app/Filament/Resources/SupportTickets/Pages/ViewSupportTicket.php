<?php

namespace App\Filament\Resources\SupportTickets\Pages;

use App\Filament\Resources\SupportTickets\Actions\SupportTicketActions;
use App\Filament\Resources\SupportTickets\SupportTicketResource;
use App\Models\SupportTicket;
use Filament\Resources\Pages\ViewRecord;

class ViewSupportTicket extends ViewRecord
{
    protected static string $resource = SupportTicketResource::class;

    public function getTitle(): string
    {
        $record = $this->getRecord();

        return $record instanceof SupportTicket ? 'Support request '.$record->reference() : 'Support request';
    }

    protected function getHeaderActions(): array
    {
        return [
            SupportTicketActions::answer(),
            SupportTicketActions::note(),
            SupportTicketActions::take(),
            SupportTicketActions::assign(),
            SupportTicketActions::addForCustomer(),
            SupportTicketActions::close(),
            SupportTicketActions::reopen(),
        ];
    }
}
