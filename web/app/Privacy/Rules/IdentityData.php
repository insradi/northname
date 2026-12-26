<?php

namespace App\Privacy\Rules;

use App\Enums\RegistryBackend;
use App\Models\Contact;
use App\Privacy\HolderUse;
use App\Privacy\Period;
use App\Privacy\RetentionRule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * A .fi holder's personal identity code or birth date is only for Traficom, for whom Northname processes it (registrar
 * guide 2.8): once no .fi domain or order needs it, it goes. The holder type of an organisation stays; it isn't
 * personal.
 */
final class IdentityData implements RetentionRule
{
    public function key(): string
    {
        return 'identity_data';
    }

    public function data(): string
    {
        return __('A .fi holder’s personal identity code or date of birth');
    }

    public function period(): string
    {
        return __('Removed :period after the holder’s last .fi domain leaves us or their order ends', ['period' => Period::days($this->days())]);
    }

    public function reason(): string
    {
        return __('Traficom needs it while a .fi domain is with us. We keep it for Traficom and have no other use for it.');
    }

    public function apply(CarbonImmutable $now): int
    {
        $before = $now->subDays($this->days());
        $changed = 0;

        Contact::withTrashed()->whereNotNull('registry_data')->chunkById(200, function (Collection $contacts) use ($before, &$changed): void {
            foreach ($contacts as $contact) {
                $data = $contact->getAttribute('registry_data');

                if (! is_array($data) || (! array_key_exists('fi_identity', $data) && ! array_key_exists('fi_birth_date', $data))) {
                    continue;
                }

                if (HolderUse::inUse($contact, [RegistryBackend::FiEpp]) || HolderUse::lastUsed($contact, [RegistryBackend::FiEpp])->greaterThan($before)) {
                    continue;
                }

                unset($data['fi_identity'], $data['fi_birth_date']);

                // Nothing a registry has changes, so the contact isn't sent again (DynadotContacts compares updated_at).
                Contact::withoutTimestamps(fn () => $contact->forceFill(['registry_data' => $data === [] ? null : $data])->save());
                $changed++;
            }
        });

        return $changed;
    }

    private function days(): int
    {
        return config()->integer('northname.retention.identity_data_days');
    }
}
