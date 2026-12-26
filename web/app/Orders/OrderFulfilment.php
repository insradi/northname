<?php

namespace App\Orders;

use App\Billing\Ledger;
use App\Enums\DomainContactRole;
use App\Enums\DomainStatus;
use App\Enums\LedgerEntryType;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\RegistryOperationType;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Tld;
use App\Registry\Pipeline\OperationQueue;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Turns a paid order into registry operations. Safe to call again: only pending items are picked up, and each
 * item action has an idempotency key.
 */
class OrderFulfilment
{
    public function __construct(
        private readonly OperationQueue $operations,
        private readonly OrderItemProgress $progress,
        private readonly Ledger $ledger,
    ) {}

    public function start(Order $order): void
    {
        if ($order->status !== OrderStatus::Paid && $order->status !== OrderStatus::Provisioning) {
            throw new LogicException("Order {$order->uuid} is not paid, so it can't be fulfilled.");
        }

        DB::transaction(function () use ($order): void {
            $order->update(['status' => OrderStatus::Provisioning]);

            // Locked, so two runs at the same moment can't both pick up an item (a top-up would be credited twice).
            $items = $order->items()->with(['tld', 'domain'])->where('status', OrderItemStatus::Pending->value)->lockForUpdate()->get();

            foreach ($items as $item) {
                if ($item->type === OrderItemType::Register) {
                    $this->register($order, $item);
                } elseif ($item->type === OrderItemType::Renew) {
                    $this->renew($order, $item);
                } elseif ($item->type === OrderItemType::Restore) {
                    $this->restore($order, $item);
                } elseif ($item->type === OrderItemType::Transfer) {
                    $this->transfer($order, $item);
                } elseif ($item->type === OrderItemType::CreditTopUp) {
                    $this->topUp($order, $item);
                }
            }
        });

        $order->refresh()->refreshFulfilmentStatus();
    }

    private function register(Order $order, OrderItem $item): void
    {
        $tld = $item->tld;
        $name = $item->domain_name;

        if ($tld === null || $name === null || $name === '') {
            $this->progress->failed($item, 'The order item has no TLD or domain name.');

            return;
        }

        $domain = $this->record($order, $item, $tld, $name);

        if ($domain === null) {
            $this->progress->failed($item, "{$name} already belongs to another account.");

            return;
        }

        $this->assignContact($order, $domain);
        $item->update(['domain_id' => $domain->id, 'status' => OrderItemStatus::Provisioning]);

        $this->operations->queue(
            $tld->backend,
            RegistryOperationType::Register,
            ['domain' => $name, 'years' => $item->years ?? 1],
            $domain,
            $item,
            "order_item:{$item->id}:register",
        );
    }

    private function topUp(Order $order, OrderItem $item): void
    {
        $this->ledger->credit($order->account()->firstOrFail(), $item->amount_cents, LedgerEntryType::TopUp, 'Account credit top-up', [
            'order_id' => $order->id,
        ]);

        $item->update(['status' => OrderItemStatus::Completed]);
    }

    private function renew(Order $order, OrderItem $item): void
    {
        $domain = $item->domain;
        $expiresAt = $domain?->getAttribute('expires_at');
        $tld = $item->tld ?? $domain?->tld;

        if ($domain === null || $tld === null || ! $expiresAt instanceof CarbonInterface) {
            $this->progress->failed($item, 'The domain to renew or its current expiry date is unknown.');

            return;
        }

        if ($this->hasMoved($order, $item, $domain)) {
            return;
        }

        $item->update(['status' => OrderItemStatus::Provisioning]);

        $this->operations->queue(
            $tld->backend,
            RegistryOperationType::Renew,
            ['domain' => $domain->name, 'years' => $item->years ?? 1, 'current_expiry' => $expiresAt->toDateString()],
            $domain,
            $item,
            "order_item:{$item->id}:renew",
        );
    }

    /**
     * A domain in redemption comes back with a year's renewal (P42). Like a renewal, the operation carries the expiry
     * the domain had, so a repeated attempt recognises a restore that already went through.
     */
    private function restore(Order $order, OrderItem $item): void
    {
        $domain = $item->domain;
        $expiresAt = $domain?->getAttribute('expires_at');
        $tld = $item->tld ?? $domain?->tld;

        if ($domain === null || $tld === null || ! $expiresAt instanceof CarbonInterface) {
            $this->progress->failed($item, 'The domain to restore or the expiry date it had is unknown.');

            return;
        }

        if ($this->hasMoved($order, $item, $domain)) {
            return;
        }

        $item->update(['status' => OrderItemStatus::Provisioning]);

        $this->operations->queue(
            $tld->backend,
            RegistryOperationType::Restore,
            ['domain' => $domain->name, 'years' => 1, 'current_expiry' => $expiresAt->toDateString()],
            $domain,
            $item,
            "order_item:{$item->id}:restore",
        );
    }

    /**
     * A domain from another registrar (P66). Its code has waited, encrypted, on the order item; now it goes with the domain,
     * where the registry operation reads it, and is forgotten as soon as the transfer is through or refused.
     */
    private function transfer(Order $order, OrderItem $item): void
    {
        $tld = $item->tld ?? $item->domain?->tld;
        $name = $item->domain->name ?? $item->domain_name;

        if ($tld === null || $name === null || $name === '') {
            $this->progress->failed($item, 'The domain to transfer is missing from the order.');

            return;
        }

        $domain = $this->record($order, $item, $tld, $name);

        if ($domain === null || $domain->status === DomainStatus::Active) {
            $this->progress->failed($item, "{$name} is already here, in this account or another one.");

            return;
        }

        if ($item->transfer_code !== null) {
            $domain->update(['auth_code' => $item->transfer_code]);
        }

        $this->assignContact($order, $domain);
        $item->update(['domain_id' => $domain->id, 'status' => OrderItemStatus::Provisioning, 'transfer_code' => null]);

        $this->operations->queue(
            $tld->backend,
            RegistryOperationType::Transfer,
            ['domain' => $domain->name, 'years' => $item->years ?? 1],
            $domain,
            $item,
            "order_item:{$item->id}:transfer",
        );
    }

    /**
     * Our record of a domain that is ordered. A name that comes back to the account starts anew in its old record; one that
     * another account had before gets a new one. Null when another account has it, or a person has to look first.
     */
    private function record(Order $order, OrderItem $item, Tld $tld, string $name): ?Domain
    {
        $domain = $item->domain ?? Domain::query()->where('name', $name)->first();

        if ($domain !== null && $domain->account_id !== $order->account_id) {
            if (! FormerDomain::canMakeWay($domain)) {
                return null;
            }

            FormerDomain::makeWay($domain);
            $domain = null;
        }

        if ($domain !== null && in_array($domain->status, Domain::GONE, true)) {
            $domain->contacts()->detach();
            $domain->nameservers()->delete();
            $domain->dsRecords()->delete();
            // A discount on every renewal (P71) ended when it left.
            $domain->promoCodes()->detach();
            $domain->update([
                'status' => DomainStatus::Provisioning, 'registry_id' => null, 'registered_at' => null, 'expires_at' => null, 'auth_code' => null, 'whois_privacy' => null,
            ]);
        }

        return $domain ?? Domain::create([
            'account_id' => $order->account_id,
            'tld_id' => $tld->id,
            'name' => $name,
            'unicode_name' => idn_to_utf8($name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $name,
            'status' => DomainStatus::Provisioning,
        ]);
    }

    /**
     * The order was paid after the domain had gone to another account (P66): its new owners renew it, and the money goes back.
     */
    private function hasMoved(Order $order, OrderItem $item, Domain $domain): bool
    {
        if ($domain->account_id === $order->account_id) {
            return false;
        }

        $this->progress->failed($item, "{$domain->name} has moved to another account since it was ordered.");

        return true;
    }

    /**
     * The contact chosen at checkout takes every role (P30); orders without one fall back to the account's default.
     */
    private function assignContact(Order $order, Domain $domain): void
    {
        if ($domain->contacts()->exists()) {
            return;
        }

        $contact = $order->contact_id === null
            ? null
            : Contact::query()->where('account_id', $domain->account_id)->whereKey($order->contact_id)->first();

        $contact ??= Contact::query()
            ->where('account_id', $domain->account_id)
            ->where('is_default', true)
            ->first();

        if ($contact === null) {
            return;
        }

        foreach (DomainContactRole::cases() as $role) {
            $domain->contacts()->attach($contact->id, ['role' => $role->value]);
        }
    }
}
