<?php

namespace App\Portfolio;

use App\ClientArea\Labels;
use App\Enums\BulkAction;
use App\Enums\BulkRunStatus;
use App\Models\BulkRunItem;

/**
 * How doing one thing to many domains reads to customers (P66).
 */
final class BulkTexts
{
    /**
     * As a choice above the list of domains.
     */
    public static function choice(BulkAction $action): string
    {
        return match ($action) {
            BulkAction::Renew => __('Renew them'),
            BulkAction::AutoRenewOn => __('Switch automatic renewal on'),
            BulkAction::AutoRenewOff => __('Switch automatic renewal off'),
            BulkAction::Nameservers => __('Change their nameservers'),
            BulkAction::Template => __('Set up a service in their DNS'),
            BulkAction::Lock => __('Lock them against transfer'),
            BulkAction::Unlock => __('Unlock them for transfer'),
            BulkAction::Move => __('Move them to another account'),
        };
    }

    /**
     * As the title of its page.
     */
    public static function title(BulkAction $action, int $count): string
    {
        $with = ['count' => $count];

        return match ($action) {
            BulkAction::Renew => trans_choice('Renew :count domain|Renew :count domains', $count, $with),
            BulkAction::AutoRenewOn => trans_choice('Automatic renewal on for :count domain|Automatic renewal on for :count domains', $count, $with),
            BulkAction::AutoRenewOff => trans_choice('Automatic renewal off for :count domain|Automatic renewal off for :count domains', $count, $with),
            BulkAction::Nameservers => trans_choice('New nameservers for :count domain|New nameservers for :count domains', $count, $with),
            BulkAction::Template => trans_choice('Set up a service for :count domain|Set up a service for :count domains', $count, $with),
            BulkAction::Lock => trans_choice('Lock :count domain|Lock :count domains', $count, $with),
            BulkAction::Unlock => trans_choice('Unlock :count domain|Unlock :count domains', $count, $with),
            BulkAction::Move => trans_choice('Move :count domain to another account|Move :count domains to another account', $count, $with),
        };
    }

    /**
     * What it means, before the customer says yes.
     */
    public static function about(BulkAction $action): string
    {
        return match ($action) {
            BulkAction::Renew => __('All in one order, which you pay once. If one of them can’t be renewed, its price goes back to your account credit.'),
            BulkAction::AutoRenewOn => __('We renew each domain for a year from your account credit, in good time before it expires, if the credit covers the price.'),
            BulkAction::AutoRenewOff => __('We go on reminding you before a domain expires, but renew it only when you order it.'),
            BulkAction::Nameservers => __('A domain’s website and email work only if the new nameservers know it. Set it up there first.'),
            BulkAction::Template => __('You see what changes in each domain before anything does.'),
            BulkAction::Lock => __('A locked domain can’t be moved to another registrar. A .fi domain is locked by taking its transfer key away.'),
            BulkAction::Unlock => __('An unlocked domain can be moved to another registrar with its transfer code. .fi domains have no lock: ask for a transfer key on the domain’s page instead.'),
            BulkAction::Move => __('To somebody else’s account here, or another one of yours. The domains stay registered through us, and go on working.'),
        };
    }

    /**
     * Where one domain stands.
     *
     * @return array{0: string, 1: string} Label and badge tone
     */
    public static function status(BulkRunItem $item): array
    {
        $operation = $item->registryOperation;

        return match (true) {
            $item->problem !== null => [__('Left as it was'), 'bad'],
            $item->done_at !== null => [__('Done'), 'ok'],
            $operation !== null => Labels::operationStatus($operation),
            $item->run?->status === BulkRunStatus::Held => [__('Waiting for the owners'), 'busy'],
            $item->run?->status === BulkRunStatus::Cancelled => [__('Cancelled'), 'muted'],
            // The operation's row has gone (kept for three years).
            $item->run?->status === BulkRunStatus::Finished => [__('Done'), 'ok'],
            default => [__('Waiting for its turn'), 'busy'],
        };
    }

    public static function isOver(BulkRunItem $item): bool
    {
        return $item->problem !== null || $item->done_at !== null || $item->registryOperation?->status->isFinished() === true;
    }
}
