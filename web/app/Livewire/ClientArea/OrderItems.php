<?php

namespace App\Livewire\ClientArea;

use App\Enums\OrderItemStatus;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Promotions\Discounts;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * What an order is for, what it costs, and where each of its domains stands (P66). While the registries work on it, the
 * page asks again by itself.
 */
class OrderItems extends Component
{
    /** After twenty minutes it leaves asking to the customer: a transfer may take days. */
    private const TRIES = 240;

    #[Locked]
    public string $order;

    #[Locked]
    public int $tries = 0;

    public function mount(Order $of): void
    {
        $this->order = $of->uuid;
    }

    public function look(): void
    {
        $this->tries++;
    }

    public function render(Discounts $discounts): View
    {
        $order = Order::query()->where('uuid', $this->order)->firstOrFail();
        $user = auth()->user();
        abort_unless($user instanceof User && $user->accounts()->whereKey($order->account_id)->exists(), 404);

        $items = $order->items()->with(['tld', 'domain', 'discounts.promoCode'])->orderBy('id')->get();
        $over = $items->filter(fn (OrderItem $item): bool => ! in_array($item->status, [OrderItemStatus::Pending, OrderItemStatus::Provisioning], true))->count();
        $running = in_array($order->status, [OrderStatus::Paid, OrderStatus::Provisioning], true) && ! $order->awaitsReview();
        $renewals = [];

        foreach ($items as $item) {
            $renewals[$item->id] = $discounts->renewalOf($item);
        }

        return view('livewire.client-area.order-items', [
            'placed' => $order,
            'items' => $items,
            'renewals' => $renewals,
            // Before anybody has paid, and when nobody did, there is nothing to say about each domain.
            'shown' => ! in_array($order->status, [OrderStatus::PendingPayment, OrderStatus::Expired, OrderStatus::Cancelled], true),
            'over' => $over,
            'running' => $running,
            'asking' => $running && $this->tries < self::TRIES,
        ]);
    }
}
