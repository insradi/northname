<?php

namespace App\Helpdesk;

use App\Enums\StaffAbility;
use App\Enums\SupportChannel;
use App\Enums\SupportMessageKind;
use App\Enums\SupportTicketKind;
use App\Enums\SupportTicketStatus;
use App\Helpdesk\Inbound\InboundEmail;
use App\Models\Account;
use App\Models\CannedReply;
use App\Models\Domain;
use App\Models\Order;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\SupportRequestAnswered;
use App\Notifications\SupportRequestReceived;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use App\Support\Localization\Locales;
use App\Support\StaffAccess;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Notifications\Notification as MailNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use LogicException;

/**
 * Support requests (P58), from the first message to closing. A request from the client area carries the account, and
 * optionally one of its domains and orders; one from the public form or a new email stays apart from every account.
 * The customer gets an acknowledgement at once and every answer by email, and staff hear about each new message in the
 * admin. Staff's steps are audited under the request's UUID; the messages themselves are the record of what was said.
 */
class SupportDesk
{
    /** Longest message kept, in characters (a web message is limited to `max_message_length` before it gets here). */
    public const MAX_STORED = 20000;

    public function __construct(private readonly SupportStaffAlerts $staff) {}

    /**
     * A request from the client area, by a member of the account. A notice of withdrawal (P50) is confirmed by
     * App\Checkout\Withdrawals, with what the law asks for.
     */
    public function openForAccount(User $user, Account $account, string $subject, string $body, ?Domain $domain = null, ?Order $order = null, ?string $ip = null, SupportTicketKind $kind = SupportTicketKind::Question): SupportTicket
    {
        if (($domain !== null && $domain->account_id !== $account->id) || ($order !== null && $order->account_id !== $account->id)) {
            throw new LogicException('A support request names only its own account’s domains and orders.');
        }

        $ticket = DB::transaction(function () use ($user, $account, $subject, $body, $domain, $order, $ip, $kind): SupportTicket {
            $ticket = SupportTicket::create([
                'kind' => $kind,
                'channel' => SupportChannel::Web,
                'account_id' => $account->id,
                'user_id' => $user->id,
                'name' => self::clip((string) $user->name, 150),
                'email' => mb_strtolower((string) $user->email),
                'locale' => $user->preferredLocale(),
                'subject' => self::clip($subject, 200),
                'domain_id' => $domain?->id,
                'domain_name' => $domain?->name,
                'order_id' => $order?->id,
                'status' => SupportTicketStatus::Open,
                'respond_by' => self::respondBy(now()),
                'ip' => $ip,
                'last_message_at' => now(),
            ]);

            $this->addMessage($ticket, SupportMessageKind::Customer, SupportChannel::Web, $body, $user);
            Audit::record('support.request_opened', $user, ['support_ticket' => $ticket->uuid, 'channel' => 'client_area'], $account->id);

            return $ticket;
        });

        if ($kind === SupportTicketKind::Question) {
            $user->notify(new SupportRequestReceived($ticket));
        }

        $this->staff->received($ticket);

        return $ticket;
    }

    /**
     * A request from the public form. Nobody has shown that the address it gives is theirs, so it stays apart from
     * every account and is answered only by email, with a signed link to the conversation.
     *
     * @throws SupportProblem when this address has sent as many requests as a day allows
     */
    public function openFromForm(string $name, string $email, string $subject, string $body, ?string $domainName, string $locale, ?string $ip, SupportTicketKind $kind = SupportTicketKind::Question): SupportTicket
    {
        $email = mb_strtolower(trim($email));
        $limit = $kind === SupportTicketKind::Withdrawal ? 'withdrawals_per_email_per_day' : 'requests_per_email_per_day';

        if ($this->openedToday($email, $kind) >= config()->integer('northname.support.'.$limit)) {
            throw new SupportProblem(__('This address has sent us several requests today. We will answer them soon; please wait for our answer.'));
        }

        $ticket = DB::transaction(function () use ($name, $email, $subject, $body, $domainName, $locale, $ip, $kind): SupportTicket {
            $ticket = SupportTicket::create([
                'kind' => $kind,
                'channel' => SupportChannel::Web,
                'name' => self::clip($name, 150),
                'email' => $email,
                'locale' => Locales::supportedOrNull($locale) ?? Locales::default(),
                'subject' => self::clip($subject, 200),
                'domain_name' => $domainName,
                // For staff: which of our domains it is about, if it is one.
                'domain_id' => $domainName === null ? null : Domain::query()->where('name', $domainName)->value('id'),
                'status' => SupportTicketStatus::Open,
                'respond_by' => self::respondBy(now()),
                'ip' => $ip,
                'last_message_at' => now(),
            ]);

            $this->addMessage($ticket, SupportMessageKind::Customer, SupportChannel::Web, $body, null, $email);
            Audit::record('support.request_opened', null, ['support_ticket' => $ticket->uuid, 'channel' => 'form']);

            return $ticket;
        });

        if ($kind === SupportTicketKind::Question) {
            Notification::route('mail', $email)->notify((new SupportRequestReceived($ticket))->locale($ticket->locale));
        }

        $this->staff->received($ticket);

        return $ticket;
    }

    /**
     * A new email to the support address that answers no request (Inbound\SupportMailbox). Like the public form, it
     * stays apart from every account; past the day's limit for its sender it is kept without an acknowledgement, and so is
     * one whose sender's address may be made up ($acknowledge) or that looks like spam.
     */
    public function openFromEmail(InboundEmail $email, string $body, bool $acknowledge = true, bool $spam = false): SupportTicket
    {
        $from = (string) $email->from;
        $acknowledge = $acknowledge && $this->openedToday($from, SupportTicketKind::Question) < config()->integer('northname.support.requests_per_email_per_day');

        $ticket = DB::transaction(function () use ($email, $from, $body, $spam): SupportTicket {
            $ticket = SupportTicket::create([
                'channel' => SupportChannel::Email,
                'name' => self::clip($email->fromName !== '' ? $email->fromName : Str::before($from, '@'), 150),
                'email' => $from,
                'locale' => Locales::default(),
                'subject' => self::clip(($spam ? '[Spam?] ' : '').($email->subject !== '' ? $email->subject : '(no subject)'), 200),
                'status' => SupportTicketStatus::Open,
                'respond_by' => self::respondBy(now()),
                'last_message_at' => now(),
            ]);

            $this->addMessage($ticket, SupportMessageKind::Customer, SupportChannel::Email, $body, null, $from, $email->messageId, $email->attachments);
            Audit::record('support.request_opened', null, ['support_ticket' => $ticket->uuid, 'channel' => 'email']);

            return $ticket;
        });

        if ($acknowledge) {
            Notification::route('mail', $from)->notify((new SupportRequestReceived($ticket))->locale($ticket->locale));
        }

        $this->staff->received($ticket);

        return $ticket;
    }

    /**
     * The customer writes again: on the request's page, through the link in an email, or by replying to one. The
     * request waits for our answer again, and staff hear about it.
     */
    public function customerReply(SupportTicket $ticket, string $body, SupportChannel $channel, ?User $user = null, ?string $fromEmail = null, ?string $messageId = null, int $attachments = 0): SupportMessage
    {
        $message = DB::transaction(function () use ($ticket, $body, $channel, $user, $fromEmail, $messageId, $attachments): SupportMessage {
            $message = $this->addMessage($ticket, SupportMessageKind::Customer, $channel, $body, $user, $fromEmail, $messageId, $attachments);
            $this->waitForUs($ticket);

            return $message;
        });

        $this->staff->customerWrote($ticket);

        return $message;
    }

    /**
     * Our answer: shown in the conversation and emailed to the customer. The request is then theirs to answer, and
     * becomes the answering staff member's if nobody had it.
     */
    public function answer(SupportTicket $ticket, User $staff, string $body): SupportMessage
    {
        self::requireText($body, 'Write the answer first.');

        $message = DB::transaction(function () use ($ticket, $staff, $body): SupportMessage {
            $message = $this->addMessage($ticket, SupportMessageKind::Staff, SupportChannel::Web, $body, $staff);

            $ticket->update([
                'status' => SupportTicketStatus::Answered,
                'respond_by' => null,
                'reminded_at' => null,
                'assigned_to' => $ticket->assigned_to ?? $staff->id,
                'last_message_at' => now(),
                'closed_at' => null,
                'closed_by' => null,
            ]);

            $this->audit('support.answered', $ticket, $staff);

            return $message;
        });

        $this->sendToCustomer($ticket, new SupportRequestAnswered($ticket, $message));

        return $message;
    }

    /**
     * A note for staff only: never shown to the customer, never emailed.
     */
    public function note(SupportTicket $ticket, User $staff, string $body): SupportMessage
    {
        self::requireText($body, 'Write the note first.');

        $message = $this->addMessage($ticket, SupportMessageKind::Note, SupportChannel::Web, $body, $staff);
        $this->audit('support.note_added', $ticket, $staff);

        return $message;
    }

    /**
     * Something the customer sent another way (an email to the general reply-to address, a call), entered by staff as
     * the customer's. The request waits for our answer again.
     */
    public function addForCustomer(SupportTicket $ticket, User $staff, string $body): SupportMessage
    {
        self::requireText($body, 'Write the customer’s message first.');

        return DB::transaction(function () use ($ticket, $staff, $body): SupportMessage {
            $message = $this->addMessage($ticket, SupportMessageKind::Customer, SupportChannel::Staff, $body);
            $this->waitForUs($ticket);
            $this->audit('support.customer_message_added', $ticket, $staff);

            return $message;
        });
    }

    /**
     * An email that carried the request's reply address from an address that isn't the customer's: kept for staff as
     * a note, never shown to the customer or taken as theirs.
     */
    public function holdEmail(SupportTicket $ticket, InboundEmail $email, string $body): SupportMessage
    {
        $message = $this->addMessage($ticket, SupportMessageKind::Note, SupportChannel::Email, $body, null, $email->from, $email->messageId, $email->attachments, unverified: true);
        $this->staff->heldEmail($ticket);

        return $message;
    }

    /**
     * Gives the request to a staff member who answers customers, or to nobody.
     */
    public function assign(SupportTicket $ticket, ?User $assignee, User $staff): void
    {
        if ($assignee !== null && ! ($assignee->is_staff && StaffAccess::allows(StaffAbility::SupportCustomers, $assignee))) {
            throw new SupportProblem('Only staff who answer customers can be given a request.');
        }

        $ticket->update(['assigned_to' => $assignee?->id]);
        $this->audit('support.assigned', $ticket, $staff, ['assigned_to' => $assignee?->id]);

        if ($assignee !== null && $assignee->id !== $staff->id) {
            $this->staff->assigned($ticket, $assignee);
        }
    }

    /**
     * Closed by staff, by the customer ("solved"), or by itself after a quiet time (closeQuiet()). Writing to it
     * again opens it.
     */
    public function close(SupportTicket $ticket, ?User $by): void
    {
        if ($ticket->status === SupportTicketStatus::Closed) {
            throw new SupportProblem('The request is closed already.');
        }

        $ticket->update([
            'status' => SupportTicketStatus::Closed,
            'respond_by' => null,
            'reminded_at' => null,
            'closed_at' => now(),
            'closed_by' => $by?->id,
        ]);

        Audit::record('support.closed', $by, [
            'support_ticket' => $ticket->uuid,
            'by' => match (true) {
                $by === null => 'automatically',
                $by->is_staff => 'staff',
                default => 'customer',
            },
        ], $ticket->account_id);
    }

    public function reopen(SupportTicket $ticket, User $staff): void
    {
        if ($ticket->status !== SupportTicketStatus::Closed) {
            throw new SupportProblem('The request is open already.');
        }

        $ticket->update([
            'status' => SupportTicketStatus::Open,
            'respond_by' => self::respondBy(now()),
            'reminded_at' => null,
            'closed_at' => null,
            'closed_by' => null,
        ]);

        $this->audit('support.reopened', $ticket, $staff);
    }

    /**
     * Reminds staff of every request waiting past its answer time, again every `remind_every_hours`.
     */
    public function remindOverdue(?CarbonInterface $now = null): int
    {
        $now = CarbonImmutable::instance($now ?? now());
        $again = $now->subHours(config()->integer('northname.support.remind_every_hours'));
        $reminded = 0;

        $overdue = SupportTicket::query()
            ->where('status', SupportTicketStatus::Open->value)
            ->where('respond_by', '<=', $now)
            ->where(fn ($query) => $query->whereNull('reminded_at')->orWhere('reminded_at', '<=', $again))
            ->get();

        foreach ($overdue as $ticket) {
            $this->staff->overdue($ticket);
            $ticket->update(['reminded_at' => $now]);
            $reminded++;
        }

        return $reminded;
    }

    /**
     * Answered requests nobody wrote to for `close_after_days` close by themselves. Nobody is emailed: the answer said
     * how to write again, and writing again opens the request.
     */
    public function closeQuiet(?CarbonInterface $now = null): int
    {
        $before = CarbonImmutable::instance($now ?? now())->subDays(config()->integer('northname.support.close_after_days'));
        $closed = 0;

        foreach (SupportTicket::query()->where('status', SupportTicketStatus::Answered->value)->where('last_message_at', '<', $before)->get() as $ticket) {
            $this->close($ticket, null);
            $closed++;
        }

        return $closed;
    }

    /**
     * Who hears about the answers to a request from an account: everyone in the account who wrote in it and is still
     * a member, or the account's first owner when none of them is.
     *
     * @return array<int, User>
     */
    public function participants(SupportTicket $ticket): array
    {
        $account = $ticket->account()->first();

        if ($account === null) {
            return [];
        }

        $writers = $ticket->messages()
            ->where('kind', SupportMessageKind::Customer->value)
            ->whereNotNull('user_id')
            ->pluck('user_id')
            ->push($ticket->user_id)
            ->filter()
            ->unique()
            ->all();

        $members = $account->users()->whereIn('users.id', $writers)->whereNull('users.closed_at')->orderBy('users.id')->get()->all();

        if ($members !== []) {
            return $members;
        }

        $owner = $account->firstOwner();

        return $owner === null ? [] : [$owner];
    }

    /**
     * A canned reply in the request's language, with {name}, {reference} and {domain} filled in.
     */
    public static function cannedText(CannedReply $reply, SupportTicket $ticket): string
    {
        return strtr($reply->bodyFor($ticket->locale), [
            '{name}' => $ticket->name,
            '{reference}' => $ticket->reference(),
            '{domain}' => $ticket->domain_name === null ? '' : LocaleFormat::domain($ticket->domain_name),
        ]);
    }

    public static function respondBy(CarbonInterface $from): CarbonImmutable
    {
        return CarbonImmutable::instance($from)->addHours(config()->integer('northname.support.response_hours'));
    }

    /**
     * The request waits for our answer: a second message before the answer keeps the first one's time.
     */
    private function waitForUs(SupportTicket $ticket): void
    {
        $waiting = $ticket->status === SupportTicketStatus::Open && $ticket->respond_by !== null;

        $ticket->update([
            'status' => SupportTicketStatus::Open,
            'respond_by' => $waiting ? $ticket->respond_by : self::respondBy(now()),
            'reminded_at' => $waiting ? $ticket->reminded_at : null,
            'last_message_at' => now(),
            'closed_at' => null,
            'closed_by' => null,
        ]);
    }

    private function sendToCustomer(SupportTicket $ticket, MailNotification $notification): void
    {
        if ($ticket->isGuest()) {
            Notification::route('mail', $ticket->email)->notify($notification->locale($ticket->locale));

            return;
        }

        foreach ($this->participants($ticket) as $user) {
            $user->notify($notification);
        }
    }

    private function addMessage(
        SupportTicket $ticket,
        SupportMessageKind $kind,
        SupportChannel $channel,
        string $body,
        ?User $user = null,
        ?string $from = null,
        ?string $messageId = null,
        int $attachments = 0,
        bool $unverified = false,
    ): SupportMessage {
        return SupportMessage::create([
            'support_ticket_id' => $ticket->id,
            'kind' => $kind,
            'channel' => $channel,
            'user_id' => $user?->id,
            'from_email' => $from,
            'body' => self::clip($body, self::MAX_STORED),
            'unverified_sender' => $unverified,
            'attachments_dropped' => min(max($attachments, 0), 65535),
            'email_message_id' => $messageId === null ? null : mb_substr($messageId, 0, 255),
        ]);
    }

    /**
     * New requests of this kind from this address in the last day, through a public form or by email.
     */
    private function openedToday(string $email, SupportTicketKind $kind): int
    {
        return SupportTicket::query()
            ->whereNull('account_id')
            ->where('kind', $kind->value)
            ->where('email', $email)
            ->where('created_at', '>=', now()->subDay())
            ->count();
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function audit(string $event, SupportTicket $ticket, User $staff, array $context = []): void
    {
        Audit::record($event, $staff, ['support_ticket' => $ticket->uuid, ...$context], $ticket->account_id);
    }

    private static function requireText(string $text, string $problem): void
    {
        if (trim($text) === '') {
            throw new SupportProblem($problem);
        }
    }

    private static function clip(string $text, int $length): string
    {
        return mb_substr(trim($text), 0, $length);
    }
}
