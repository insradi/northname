<?php

namespace App\NameWatch;

use App\Models\NameWatch;
use App\Models\Tld;
use Illuminate\Database\Eloquent\Builder;

/**
 * One stretch of looking at watched names (P65, App\Jobs\LookAtWatchedNames): those whose time has come, the longest due
 * first, for as long as one queue job should take. A name several customers watch is looked at once for all of them. What
 * is left waits for the next job, a minute later.
 */
class WatchRun
{
    public function __construct(
        private readonly NameLookup $lookup,
        private readonly WatchProgress $progress,
    ) {}

    /**
     * The watches that are due. An ending we don't sell any more isn't asked about.
     *
     * @return Builder<NameWatch>
     */
    public static function due(): Builder
    {
        return NameWatch::query()
            ->whereNull('ended_at')
            ->where('next_look_at', '<=', now())
            ->whereHas('tld', fn (Builder $tld): Builder => $tld->where(Tld::OPEN));
    }

    /**
     * @return int How many names were looked at
     */
    public function run(): int
    {
        $stop = now()->addSeconds(config()->integer('northname.name_watch.run_seconds'));
        $looked = 0;

        do {
            $first = self::due()->with('tld')->orderBy('next_look_at')->orderBy('id')->first();

            if (! $first instanceof NameWatch || ! $first->tld instanceof Tld) {
                break;
            }

            $names = $this->batch($first->tld);

            // Put off first: a job that is cut short must not start with the same name again, minute after minute.
            NameWatch::query()->whereNull('ended_at')->whereIn('domain', array_keys($names))->update(['next_look_at' => now()->addHour()]);

            foreach ($this->lookup->look($first->tld, $names) as $name => $seen) {
                if ($seen instanceof Sighting) {
                    $this->progress->seen($name, $seen);
                } else {
                    $this->progress->nothing($name, $seen);
                }

                $looked++;
            }
        } while (now()->lt($stop));

        return $looked;
    }

    /**
     * As many due names with this ending as go into one question.
     *
     * @return array<string, bool> Name => whether its time has come by the dates we have
     */
    private function batch(Tld $tld): array
    {
        $names = [];

        foreach (self::due()->where('tld_id', $tld->id)->orderBy('next_look_at')->orderBy('id')->limit(100)->get() as $watch) {
            if (count($names) >= NameLookup::together($tld->backend) && ! isset($names[$watch->domain])) {
                continue;
            }

            $names[$watch->domain] = ($names[$watch->domain] ?? false) || $watch->free_from?->isPast() === true;
        }

        return $names;
    }
}
