<?php

namespace App\ClientArea;

use App\Enums\DnssecState;
use App\Enums\DnsZoneStatus;
use App\Enums\DomainStatus;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\RegistryBackend;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Enums\SupportTicketStatus;
use App\Enums\WebhookDeliveryStatus;
use App\Models\DnsZone;
use App\Models\Domain;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RegistryOperation;
use App\Models\SupportTicket;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Carbon\CarbonInterface;

/**
 * How statuses and registry work read to customers in the client area (P40), with the tone of the badge that shows
 * them: ok (green), busy (in progress), bad (needs attention) or muted. Staff-only details, such as a registry's own
 * error message, are never shown here.
 */
final class Labels
{
    /**
     * @return array{0: string, 1: string} Label and badge tone
     */
    public static function domainStatus(Domain $domain): array
    {
        $expires = $domain->getAttribute('expires_at');
        $soon = now()->addDays(config()->integer('northname.client_area.expiring_days'));

        // On hold for abuse (P48): offline whatever its registration status says.
        if ($domain->isSuspended()) {
            return [__('Suspended'), 'bad'];
        }

        return match ($domain->status) {
            DomainStatus::Active => $expires instanceof CarbonInterface && $expires->lessThanOrEqualTo($soon)
                ? [__('Expires soon'), 'busy']
                : [__('Active'), 'ok'],
            DomainStatus::PendingPayment, DomainStatus::Provisioning => [__('Being registered'), 'busy'],
            DomainStatus::TransferPending => [__('Moving to :brand'), 'busy'],
            DomainStatus::Expired => [__('Expired'), 'bad'],
            DomainStatus::Redemption => [__('In redemption'), 'bad'],
            DomainStatus::TransferredOut => [__('Moved away'), 'muted'],
            DomainStatus::Deleted => [__('Deleted'), 'muted'],
            DomainStatus::Failed => [__('Not registered'), 'bad'],
        };
    }

    /**
     * @return array{0: string, 1: string} Label and badge tone
     */
    public static function orderStatus(Order $order): array
    {
        return match ($order->status) {
            OrderStatus::PendingPayment => [__('Waiting for payment'), 'busy'],
            OrderStatus::Paid => [__('Paid'), 'ok'],
            OrderStatus::Provisioning => [__('Registering'), 'busy'],
            OrderStatus::Completed => [__('Completed'), 'ok'],
            OrderStatus::PartiallyFailed => [__('Partly completed'), 'bad'],
            OrderStatus::Failed => [__('Could not be completed'), 'bad'],
            OrderStatus::Cancelled => [__('Cancelled'), 'muted'],
            OrderStatus::Expired => [__('Cancelled: not paid in time'), 'muted'],
        };
    }

    /**
     * One domain of an order (P66): what happens to it at the registry, or how it ended.
     *
     * @return array{0: string, 1: string} Label and badge tone
     */
    public static function orderItem(OrderItem $item): array
    {
        $arriving = $item->type === OrderItemType::Transfer && $item->domain?->status === DomainStatus::TransferPending;

        return match ($item->status) {
            OrderItemStatus::Pending => [__('Not started'), 'muted'],
            OrderItemStatus::Provisioning => [$arriving ? __('Waiting for the other registrar') : __('On its way'), 'busy'],
            OrderItemStatus::Completed => [__('Done'), 'ok'],
            OrderItemStatus::Failed, OrderItemStatus::Refunded => [$item->amount_cents > 0 ? __('Not done, and refunded') : __('Could not be done'), 'bad'],
            OrderItemStatus::Cancelled => [__('Cancelled'), 'muted'],
        };
    }

    /**
     * What an order's item is for.
     */
    public static function orderItemKind(OrderItem $item): string
    {
        return match ($item->type) {
            OrderItemType::Renew => __('Renewal'),
            OrderItemType::Restore => __('Restore from redemption'),
            OrderItemType::Transfer => __('Move to :brand'),
            OrderItemType::CreditTopUp => __('Account credit'),
            OrderItemType::Register => __('Registration'),
        };
    }

    /**
     * What a registry operation did or is doing, in the customer's words. Null for the checks Northname runs on its
     * own (availability, syncs), which aren't the customer's changes.
     */
    public static function operation(RegistryOperation $operation): ?string
    {
        $request = $operation->getAttribute('request');

        return match ($operation->type) {
            RegistryOperationType::Register => __('Registration'),
            RegistryOperationType::Renew => __('Renewal'),
            RegistryOperationType::Restore => __('Restore from redemption'),
            RegistryOperationType::Transfer => __('Move to :brand'),
            RegistryOperationType::SetNameservers => __('Nameserver change'),
            RegistryOperationType::SetContacts => __('Contact update'),
            RegistryOperationType::AddDs => __('DS record added'),
            RegistryOperationType::RemoveDs => __('DS record removed'),
            RegistryOperationType::SetLock => is_array($request) && ($request['locked'] ?? null) === false
                ? __('Unlocked for transfer')
                : __('Locked against transfer'),
            RegistryOperationType::AuthCode => __('Transfer code'),
            RegistryOperationType::DenyTransferAway => __('Transfer to another registrar denied'),
            RegistryOperationType::ChangeHolder => __('Change of holder'),
            RegistryOperationType::SetPrivacy => is_array($request) && ($request['hidden'] ?? null) === false
                ? __('Holder’s details made public')
                : __('Holder’s details hidden'),
            RegistryOperationType::SetHold => is_array($request) && ($request['held'] ?? null) === false
                ? __('Suspension lifted')
                : __('Suspended for abuse'),
            RegistryOperationType::Check, RegistryOperationType::Info, RegistryOperationType::Sync,
            RegistryOperationType::TransferStatus, RegistryOperationType::TransferAwayStatus => null,
        };
    }

    /**
     * @return array{0: string, 1: string} Label and badge tone
     */
    public static function operationStatus(RegistryOperation $operation): array
    {
        return match ($operation->status) {
            RegistryOperationStatus::Queued, RegistryOperationStatus::Running, RegistryOperationStatus::Retrying => [__('On its way'), 'busy'],
            RegistryOperationStatus::Waiting => [__('Being done by hand'), 'busy'],
            RegistryOperationStatus::NeedsHuman => [__('Being looked into'), 'busy'],
            RegistryOperationStatus::Succeeded => [__('Done'), 'ok'],
            RegistryOperationStatus::Failed => [__('Could not be done'), 'bad'],
            RegistryOperationStatus::Cancelled => [__('Cancelled'), 'muted'],
        };
    }

    /**
     * A zone on Northname DNS (P41): whether the nameservers have its latest records. A provider's error is for staff,
     * so a zone that keeps failing still reads "Publishing" here while staff look into it.
     *
     * @return array{0: string, 1: string} Label and badge tone
     */
    public static function zone(DnsZone $zone): array
    {
        return match (true) {
            $zone->status === DnsZoneStatus::Deleting => [__('Being deleted'), 'muted'],
            $zone->isPublished() => [__('Published'), 'ok'],
            default => [__('Publishing'), 'busy'],
        };
    }

    /**
     * DNSSEC for a zone on Northname DNS (P41).
     *
     * @return array{0: string, 1: string} Label and badge tone
     */
    public static function dnssec(DnsZone $zone): array
    {
        return match ($zone->dnssec_state) {
            DnssecState::Off => [__('Off'), 'muted'],
            DnssecState::Signing, DnssecState::Publishing => [__('Being switched on'), 'busy'],
            DnssecState::On => [__('On'), 'ok'],
            DnssecState::Unpublishing => [__('Being switched off'), 'busy'],
            DnssecState::Failed => [__('Not switched on'), 'bad'],
        };
    }

    /**
     * A support request (P58), as the customer sees it.
     *
     * @return array{0: string, 1: string} Label and badge tone
     */
    public static function supportStatus(SupportTicket $ticket): array
    {
        return match ($ticket->status) {
            SupportTicketStatus::Open => [__('Waiting for our answer'), 'busy'],
            SupportTicketStatus::Answered => [__('Answered'), 'ok'],
            SupportTicketStatus::Closed => [__('Closed'), 'muted'],
        };
    }

    /**
     * A webhook (P74): whether it gets what we send.
     *
     * @return array{0: string, 1: string} Label and badge tone
     */
    public static function webhook(WebhookEndpoint $webhook): array
    {
        return match (true) {
            ! $webhook->enabled => [__('Off'), $webhook->switched_off_at === null ? 'muted' : 'bad'],
            $webhook->failing_since !== null => [__('Nothing gets through'), 'bad'],
            default => [__('On'), 'ok'],
        };
    }

    /**
     * One thing sent to a webhook (P74).
     *
     * @return array{0: string, 1: string} Label and badge tone
     */
    public static function webhookDelivery(WebhookDelivery $delivery): array
    {
        return match ($delivery->status) {
            WebhookDeliveryStatus::Pending => $delivery->attempts === 0 ? [__('On its way'), 'busy'] : [__('To be tried again'), 'busy'],
            WebhookDeliveryStatus::Delivered => [__('Delivered'), 'ok'],
            WebhookDeliveryStatus::Failed => [__('Not delivered'), 'bad'],
            WebhookDeliveryStatus::Dropped => [__('Not sent, the webhook was off'), 'muted'],
        };
    }

    /**
     * Who the domain is registered through, as customers see it: Northname registers .fi and .ax directly.
     */
    public static function registry(RegistryBackend $backend): string
    {
        return match ($backend) {
            RegistryBackend::FiEpp => __('Traficom, directly'),
            RegistryBackend::AxManual => __('The .ax registry, directly'),
            RegistryBackend::Dynadot, RegistryBackend::Ovh => __('Through our registrar partner'),
        };
    }
}
