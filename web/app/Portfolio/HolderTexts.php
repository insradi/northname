<?php

namespace App\Portfolio;

use App\Enums\HolderChangeStatus;
use App\Enums\RegistryBackend;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Models\HolderChange;
use App\Support\Localization\LocaleFormat;

/**
 * How a change of holder reads to customers (P66).
 */
final class HolderTexts
{
    /**
     * @return array{0: string, 1: string} Label and badge tone
     */
    public static function status(HolderChange $change): array
    {
        return match ($change->status) {
            HolderChangeStatus::Held => [__('Waiting for the owners'), 'busy'],
            HolderChangeStatus::Asked => [__('On its way'), 'busy'],
            HolderChangeStatus::NeedsKey => [__('Needs a key'), 'bad'],
            HolderChangeStatus::Done => [__('Done'), 'ok'],
            HolderChangeStatus::Failed => [__('Could not be done'), 'bad'],
            HolderChangeStatus::Cancelled => [__('Cancelled'), 'muted'],
        };
    }

    /**
     * What is happening, and what the reader can do about it.
     */
    public static function about(HolderChange $change): string
    {
        $name = $change->contact()->first()?->displayName() ?? '';

        return match ($change->status) {
            HolderChangeStatus::Held => __('The account’s owners have been emailed. The change goes to the registry when they have all confirmed it, or when the waiting time is over.'),
            HolderChangeStatus::Asked => self::byHand($change)
                ? __('This registry’s changes of holder are made by hand. We do it, and may write to the present holder first.')
                : __('The registry is making :name the holder.', ['name' => $name]),
            HolderChangeStatus::NeedsKey => self::needsKey($change),
            HolderChangeStatus::Done => __(':name has been the holder since :date.', ['name' => $name, 'date' => $change->ended_at === null ? '–' : LocaleFormat::date($change->ended_at)]),
            HolderChangeStatus::Failed => __('The registry did not make the change, so the holder is the same as before. Write to us, and we find out why.'),
            HolderChangeStatus::Cancelled => $change->problem === HolderChanges::KEY_RAN_OUT
                ? __('Nobody passed on the key while it worked, so the holder is the same as before. You can start again.')
                : __('Cancelled: the holder is the same as before.'),
        };
    }

    private static function needsKey(HolderChange $change): string
    {
        $until = $change->key_sent_at?->copy()->addDays(config()->integer('northname.portfolio.holder_key_days'));

        return trim(implode(' ', [
            $change->problem === HolderChanges::KEY_REFUSED ? __('The registry didn’t accept that key.') : '',
            __('Traficom, the .fi registry, has emailed a key to the holder it has on record, and gives the domain to :name only with that key.', [
                'name' => $change->contact()->first()?->displayName() ?? '',
            ]),
            $until === null ? '' : __('The key works until :date.', ['date' => LocaleFormat::date($until)]),
        ]));
    }

    private static function byHand(HolderChange $change): bool
    {
        $domain = $change->domain()->first();

        if ($domain === null) {
            return false;
        }

        // OVH's wait for a person from the start; the others only when something is in the way.
        return $domain->tld()->first()?->backend === RegistryBackend::AxManual
            || $domain->registryOperations()
                ->where('type', RegistryOperationType::ChangeHolder->value)
                ->where('status', RegistryOperationStatus::NeedsHuman->value)
                ->exists();
    }

    /**
     * What a registry has to say about a change of holder, for the form.
     */
    public static function rules(RegistryBackend $backend): string
    {
        return match ($backend) {
            RegistryBackend::FiEpp => __('For another person or organisation Traficom emails a key to the present holder, and makes the change only with it. The key works for a month.'),
            RegistryBackend::Dynadot => __('The registrar behind this ending may ask both holders to confirm by email. After a change of holder the domain usually can’t move to another registrar for up to 60 days.'),
            RegistryBackend::AxManual, RegistryBackend::Ovh => __('We make this change by hand, and write to the present holder first. It takes a few days.'),
        };
    }
}
