<?php

namespace App\Notifications;

use App\Models\PaymentRequest;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Less than the amount due arrived. The order keeps waiting for the rest until its deadline.
 */
class PaymentPartlyReceived extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public PaymentRequest $request,
        public int $receivedCents,
        public int $remainingCents,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $order = $this->request->order;
        $expires = $this->request->getAttribute('expires_at');

        $message = (new MailMessage)
            ->subject(__('Part of your payment arrived'))
            ->line(__('We received :received, but :remaining is still due.', [
                'received' => LocaleFormat::money($this->receivedCents),
                'remaining' => LocaleFormat::money($this->remainingCents),
            ]));

        if ($expires instanceof CarbonInterface) {
            $message->line(__('Please pay the rest by :date with the same reference. If it does not arrive in time, the order is cancelled and what you paid is added to your account credit.', [
                'date' => LocaleFormat::dateTime($expires),
            ]));
        }

        return $order === null
            ? $message
            : $message->action(__('View your order'), route('account.orders.show', $order->uuid));
    }
}
