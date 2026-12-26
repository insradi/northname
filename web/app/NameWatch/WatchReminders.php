<?php

namespace App\NameWatch;

use App\Enums\WatchEnd;
use App\Models\NameWatch;
use App\Models\User;
use App\Notifications\WatchesEnding;
use Illuminate\Database\Query\Builder;

/**
 * The end of a watch (P65), once a day: it ends after a year unless the customer goes on with it. They are asked in good
 * time, about all of their names in one email. A name the account has got meanwhile needs no watching either.
 */
class WatchReminders
{
    /**
     * @return array{ended: int, reminded: int}
     */
    public function run(): array
    {
        return ['ended' => $this->end(), 'reminded' => $this->remind()];
    }

    private function end(): int
    {
        $yours = NameWatch::query()
            ->whereNull('ended_at')
            ->whereExists(fn (Builder $domains) => $domains->from('domains')
                ->whereColumn('domains.account_id', 'name_watches.account_id')
                ->whereColumn('domains.name', 'name_watches.domain')
                ->whereIn('domains.status', NameWatches::live()))
            ->update(['ended_at' => now(), 'end_reason' => WatchEnd::Yours->value, 'next_look_at' => null]);

        return $yours + NameWatch::query()
            ->whereNull('ended_at')
            ->where('ends_at', '<=', now())
            ->update(['ended_at' => now(), 'end_reason' => WatchEnd::Time->value, 'next_look_at' => null]);
    }

    /**
     * @return int How many names somebody was asked about
     */
    private function remind(): int
    {
        /** @var array<string, array{reader: User, watch: int, names: list<array{name: string, ends_at: string}>}> $letters */
        $letters = [];
        $reminded = 0;

        $soon = NameWatch::query()
            ->whereNull('ended_at')
            ->whereNull('reminded_at')
            ->where('ends_at', '<=', now()->addDays(config()->integer('northname.name_watch.remind_days')))
            ->orderBy('ends_at')
            ->orderBy('domain')
            ->get();

        foreach ($soon as $watch) {
            // Written down before the email goes, so that no failure in between can repeat it every day.
            $watch->update(['reminded_at' => now()]);
            $reader = $watch->reader();

            if ($reader === null) {
                continue;
            }

            // One email for each account somebody watches names in: its link opens that account.
            $letter = $reader->id.'-'.$watch->getAttribute('account_id');
            $letters[$letter] ??= ['reader' => $reader, 'watch' => $watch->id, 'names' => []];
            $letters[$letter]['names'][] = ['name' => $watch->domain, 'ends_at' => (string) $watch->ends_at?->toIso8601String()];
            $reminded++;
        }

        foreach ($letters as $letter) {
            $letter['reader']->notify(new WatchesEnding($letter['names'], $letter['watch']));
        }

        return $reminded;
    }
}
