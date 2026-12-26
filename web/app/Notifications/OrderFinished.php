<?php

namespace App\Notifications;

use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An order has been carried out, which every order email promises (P66): one email when the last of its domains is done, with
 * what became of each. What couldn't be done has been refunded, and its own email said so at once.
 */
class OrderFinished extends Notification implements ShouldQueue
{
    use Queueable;

    /** As many domains as the email names; the order's page has them all. */
    private const NAMED = 50;

    public function __construct(public Order $order) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $number = ['number' => OrderPlaced::number($this->order)];
        $items = $this->order->items()->with('domain')->orderBy('id')->get();
        $done = $items->filter(fn (OrderItem $item): bool => $item->status === OrderItemStatus::Completed);
        $failed = $items->reject(fn (OrderItem $item): bool => $item->status === OrderItemStatus::Completed);

        $message = (new MailMessage)->subject(match (true) {
            $failed->isEmpty() => __('Your order :number is done', $number),
            $done->isEmpty() => __('Your order :number could not be carried out', $number),
            default => __('Your order :number is done, except for some domains', $number),
        });

        foreach ($done->take(self::NAMED) as $item) {
            $message->line($this->line($item));
        }

        if ($failed->isNotEmpty()) {
            $message->line(trans_choice('This one could not be done: :domains|These could not be done: :domains', $failed->count(), [
                'domains' => $failed->take(self::NAMED)->map(fn (OrderItem $item): string => LocaleFormat::domain((string) $item->domain_name))->implode(', '),
            ]));

            if ($failed->contains(fn (OrderItem $item): bool => $item->amount_cents > 0) && $this->order->status !== OrderStatus::Cancelled) {
                $message->line(__('What you paid for that is back on your account credit.'));
            }
        }

        if ($items->count() > self::NAMED) {
            $message->line(__('The order’s page lists all of them.'));
        }

        return $message->action(__('View your order'), route('account.orders.show', $this->order->uuid));
    }

    private function line(OrderItem $item): string
    {
        $name = LocaleFormat::domain((string) $item->domain_name);
        $expires = $item->domain?->getAttribute('expires_at');

        if (! $expires instanceof CarbonInterface) {
            return match ($item->type) {
                OrderItemType::Renew => __(':domain has been renewed.', ['domain' => $name]),
                OrderItemType::Restore => __(':domain has been restored and renewed for a year.', ['domain' => $name]),
                OrderItemType::Transfer => __(':domain is now with :brand.', ['domain' => $name]),
                default => __(':domain has been registered for you.', ['domain' => $name]),
            };
        }

        $with = ['domain' => $name, 'date' => LocaleFormat::date($expires)];

        return match ($item->type) {
            OrderItemType::Renew => __(':domain has been renewed until :date.', $with),
            OrderItemType::Restore => __(':domain is back, and renewed until :date.', $with),
            OrderItemType::Transfer => __(':domain has moved to :brand, and is registered until :date.', $with),
            default => __(':domain is registered for you until :date.', $with),
        };
    }
}
