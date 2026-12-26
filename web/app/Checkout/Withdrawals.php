<?php

namespace App\Checkout;

use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\SupportTicketKind;
use App\Helpdesk\SupportDesk;
use App\Helpdesk\SupportProblem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\OrderPlaced;
use App\Notifications\WithdrawalReceived;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Notification;

/**
 * Withdrawing from an order made online (P50; Consumer Protection Act 38/1978, 6:14-6:19 §): a consumer can do it for
 * 14 days, until the order has been carried out. The notice comes through a page of its own (WithdrawalController), is
 * kept as a support request, and is confirmed at once by email with its content and time.
 *
 * An order nobody has paid is cancelled right away. Anything paid is for staff: what hasn't been carried out is stopped
 * and the money sent back within 14 days (docs/runbooks/withdrawals.md).
 */
class Withdrawals
{
    public const DAYS = 14;

    /** Where the days are counted. */
    public const TIMEZONE = 'Europe/Helsinki';

    public function __construct(
        private readonly SupportDesk $desk,
        private readonly OrderExpiry $orders,
    ) {}

    /**
     * The last moment to send the notice. A period that would end at a weekend runs through the next Monday (Act
     * 150/1930 § 5). Public holidays aren't known here, but the page takes a notice at any time and staff count them.
     */
    public static function deadline(Order $order): CarbonImmutable
    {
        $placed = $order->placed_at ?? $order->created_at ?? now();
        $last = CarbonImmutable::instance($placed)->setTimezone(self::TIMEZONE)->addDays(self::DAYS)->endOfDay();

        while ($last->isWeekend()) {
            $last = $last->addDay();
        }

        return $last;
    }

    /**
     * Whether the order's page offers it: the days are running, and something in the order hasn't been carried out, or
     * is account credit, which can be given back. What has been carried out counts too if we were never asked to start
     * at once. Automatic renewal keeps to an earlier contract, so there is nothing new to withdraw from.
     */
    public static function available(Order $order, ?CarbonInterface $now = null): bool
    {
        $over = [OrderStatus::Cancelled, OrderStatus::Expired, OrderStatus::Failed];

        if ($order->user_id === null || in_array($order->status, $over, true) || self::deadline($order)->lessThan($now ?? now())) {
            return false;
        }

        $asked = $order->agreements()->where('key', Agreements::START_NOW)->exists();

        return $order->items->contains(fn (OrderItem $item): bool => match ($item->status) {
            OrderItemStatus::Pending, OrderItemStatus::Provisioning => true,
            OrderItemStatus::Completed => $item->type === OrderItemType::CreditTopUp || ! $asked,
            default => false,
        });
    }

    /**
     * Takes a notice of withdrawal. A signed-in customer who names an order of their own accounts has it on their
     * account's record; anyone else's stays apart from every account, like the public support form's.
     *
     * @param  list<string>  $domains  Only these domains of the order, as ASCII names; empty for all of it
     *
     * @throws SupportProblem when this address has sent too many today
     */
    public function receive(string $name, string $email, ?string $orderNumber, array $domains, string $locale, ?string $ip, ?User $customer = null): SupportTicket
    {
        $orderNumber = $orderNumber === null ? null : strtoupper(trim($orderNumber));
        $order = $customer === null || $orderNumber === null ? null : self::find($customer, $orderNumber);
        $account = $order?->account()->first();
        $subject = $orderNumber === null ? __('Withdrawal from a contract') : __('Withdrawal from order :number', ['number' => $orderNumber]);
        $notice = self::notice($name, $orderNumber, $domains);

        $ticket = $customer !== null && $order !== null && $account !== null
            ? $this->desk->openForAccount($customer, $account, $subject, $notice, null, $order, $ip, SupportTicketKind::Withdrawal)
            : $this->desk->openFromForm($name, $email, $subject, $notice, $domains[0] ?? null, $locale, $ip, SupportTicketKind::Withdrawal);

        // Nothing has been paid, so there is nothing to send back. Part of an order isn't cancelled by itself.
        $cancelled = $order !== null && $domains === [] && $this->orders->cancel($order);
        $confirmation = new WithdrawalReceived($ticket, $notice, $cancelled);

        if ($customer !== null) {
            $customer->notify($confirmation);
        } else {
            Notification::route('mail', $ticket->email)->notify($confirmation->locale($ticket->locale));
        }

        return $ticket;
    }

    /**
     * The order with this number (Order::numberFrom()) in one of the customer's accounts. Numbers are random but not
     * checked against each other: should two be the same, neither is taken, and a person sorts it out.
     */
    public static function find(User $customer, string $number): ?Order
    {
        if (preg_match('/^[0-9A-F]{8}$/', $number) !== 1) {
            return null;
        }

        $orders = Order::query()
            ->whereIn('account_id', $customer->accounts()->pluck('accounts.id'))
            ->where('uuid', 'like', '%'.strtolower($number))
            ->limit(2)
            ->get();

        return $orders->count() === 1 ? $orders->first() : null;
    }

    /**
     * The customer's own orders they can still withdraw from, newest first: number => what is in it.
     *
     * @return array<string, string>
     */
    public static function offers(User $customer): array
    {
        $orders = Order::query()
            ->whereIn('account_id', $customer->accounts()->pluck('accounts.id'))
            ->where('placed_at', '>=', now()->subDays(self::DAYS + 3))
            ->with('items')
            ->latest('id')
            ->get()
            ->filter(fn (Order $order): bool => self::available($order));

        $offers = [];

        foreach ($orders as $order) {
            $names = $order->items->pluck('domain_name')->filter()->map(fn (mixed $name): string => LocaleFormat::domain((string) $name))->implode(', ');
            $offers[OrderPlaced::number($order)] = $names === '' ? __('Account credit') : $names;
        }

        return $offers;
    }

    /**
     * The notice, as the customer's own words. It repeats only what the page has checked, since the confirmation goes
     * to whatever address somebody typed.
     *
     * @param  list<string>  $domains
     */
    private static function notice(string $name, ?string $orderNumber, array $domains): string
    {
        $lines = [__('I withdraw from my contract with :brand.')];

        if ($orderNumber !== null) {
            $lines[] = __('Order: :number', ['number' => $orderNumber]);
        }

        if ($domains !== []) {
            $lines[] = __('Domains: :domains', ['domains' => implode(', ', array_map(LocaleFormat::domain(...), $domains))]);
        }

        $lines[] = __('Name: :name', ['name' => $name]);

        return implode("\n", $lines);
    }
}
