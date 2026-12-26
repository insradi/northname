<?php

namespace App\Helpdesk;

use App\Enums\StaffAbility;
use App\Enums\SupportChannel;
use App\Enums\SupportTicketKind;
use App\Models\SupportTicket;
use App\Models\User;
use App\Support\StaffAccess;
use Filament\Notifications\Notification;

/**
 * Tells staff about support requests in the admin (P58): a new one, the customer writing again, an email from another
 * address, one waiting past its time, and one given to someone. To the staff member it is assigned to while they may
 * answer customers, otherwise to everyone who may. The alerts name the request, never what the customer wrote: that is
 * on the request's page.
 */
class SupportStaffAlerts
{
    public function received(SupportTicket $ticket): void
    {
        if ($ticket->kind === SupportTicketKind::Withdrawal) {
            $this->tell(null, Notification::make()->danger()
                ->title('A customer withdraws from a contract: '.$ticket->reference())
                ->body(self::source($ticket).' Stop what has not been carried out yet, and send the money back by '.now()->addDays(14)->format('Y-m-d').' (docs/runbooks/withdrawals.md).'));

            return;
        }

        $this->tell(null, Notification::make()->info()
            ->title('New support request '.$ticket->reference())
            ->body(self::source($ticket).' Answer by '.self::time($ticket).'.'));
    }

    public function customerWrote(SupportTicket $ticket): void
    {
        $this->tell($ticket->assignee()->first(), Notification::make()->info()
            ->title('The customer wrote again in '.$ticket->reference())
            ->body('Answer by '.self::time($ticket).'.'));
    }

    public function heldEmail(SupportTicket $ticket): void
    {
        $this->tell($ticket->assignee()->first(), Notification::make()->warning()
            ->title('An email for '.$ticket->reference().' came from another address')
            ->body('It was sent to the request’s reply address, but not from the customer’s own. It is kept as an internal note, and the customer doesn’t see it.'));
    }

    public function overdue(SupportTicket $ticket): void
    {
        $this->tell($ticket->assignee()->first(), Notification::make()->danger()
            ->title('Support request '.$ticket->reference().' is waiting past its time')
            ->body('It had to be answered by '.self::time($ticket).'.'));
    }

    public function assigned(SupportTicket $ticket, User $to): void
    {
        Notification::make()->info()
            ->title('Support request '.$ticket->reference().' is yours')
            ->body($ticket->respond_by === null ? 'Someone gave it to you.' : 'Someone gave it to you. Answer by '.self::time($ticket).'.')
            ->sendToDatabase($to);
    }

    private static function source(SupportTicket $ticket): string
    {
        return match (true) {
            ! $ticket->isGuest() => 'From a customer’s account.',
            $ticket->channel === SupportChannel::Email => 'By email, from someone not signed in.',
            default => 'From the public form, from someone not signed in.',
        };
    }

    private static function time(SupportTicket $ticket): string
    {
        return ($ticket->respond_by?->format('Y-m-d H:i') ?? '-').' UTC';
    }

    private function tell(?User $assignee, Notification $notification): void
    {
        if ($assignee !== null && $assignee->is_staff && StaffAccess::allows(StaffAbility::SupportCustomers, $assignee)) {
            $notification->sendToDatabase($assignee);

            return;
        }

        $staff = User::query()->where('is_staff', true)->get()->filter(fn (User $user): bool => StaffAccess::allows(StaffAbility::SupportCustomers, $user));

        if ($staff->isNotEmpty()) {
            $notification->sendToDatabase($staff);
        }
    }
}
