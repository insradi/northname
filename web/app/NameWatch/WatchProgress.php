<?php

namespace App\NameWatch;

use App\Enums\WatchEnd;
use App\Enums\WatchNews;
use App\Enums\WatchStage;
use App\Models\NameWatch;
use App\Models\NameWatchNotice;
use App\Notifications\WatchedNameNews;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What a look means for everybody who watches the name (P65): the stage and dates they see, the email they get, and when
 * the next look is.
 *
 * An email goes out when a name moves on: once of each kind, until the name is kept after all and it can start again.
 * The first look only finds out how things stand, which the customer sees on the page, so it writes to nobody, unless the
 * name is free. A name that became free ends the watch.
 */
class WatchProgress
{
    public function seen(string $name, Sighting $sighting): void
    {
        foreach (NameWatch::query()->whereNull('ended_at')->where('domain', $name)->pluck('id') as $id) {
            DB::transaction(fn () => $this->update((int) $id, $sighting));
        }
    }

    /**
     * @param  string  $why  For staff
     */
    public function nothing(string $name, string $why): void
    {
        foreach (NameWatch::query()->whereNull('ended_at')->where('domain', $name)->get() as $watch) {
            $watch->update(['problem' => Str::limit($why, 490), 'next_look_at' => WatchSchedule::again($watch, CarbonImmutable::now())]);
        }
    }

    private function update(int $id, Sighting $sighting): void
    {
        $watch = NameWatch::query()->whereNull('ended_at')->lockForUpdate()->find($id);

        // The customer stopped it meanwhile.
        if (! $watch instanceof NameWatch) {
            return;
        }

        $now = CarbonImmutable::now();
        $sighting = self::byItsDates($watch, $sighting);
        $stays = $sighting->stage === $watch->stage || ($sighting->vague && $watch->stage !== WatchStage::New);
        $watch->fill(['looked_at' => $now, 'problem' => null]);

        if ($stays) {
            $watch->doubted_stage = null;
            self::date($watch, $sighting);
        } elseif (self::isDoubtful($watch, $sighting) && $watch->doubted_stage !== $sighting->stage) {
            $watch->doubted_stage = $sighting->stage;
        } else {
            $this->move($watch, $sighting, $now);
        }

        $watch->next_look_at = $watch->ended_at === null ? WatchSchedule::next($watch, $now) : null;
        $watch->save();
    }

    private function move(NameWatch $watch, Sighting $sighting, CarbonImmutable $now): void
    {
        $news = self::news($watch, $sighting->stage);
        $watch->fill(['stage' => $sighting->stage, 'stage_since' => $now, 'doubted_stage' => null, 'premium' => $sighting->premium]);
        self::date($watch, $sighting);

        if ($news !== null) {
            $this->tell($watch, $news);
        }

        if ($sighting->stage === WatchStage::Free) {
            $watch->fill(['ended_at' => $now, 'end_reason' => WatchEnd::Free]);
        } elseif ($sighting->stage === WatchStage::Taken) {
            $watch->round++;
        }
    }

    /**
     * The public record may drop a name before the registry gives it out. By the dates we have, its holder can still renew
     * it, so it has expired and no more.
     */
    private static function byItsDates(NameWatch $watch, Sighting $sighting): Sighting
    {
        return $sighting->stage === WatchStage::Withheld && $watch->expires_at?->isPast() === true && $watch->free_from?->isFuture() === true
            ? new Sighting(WatchStage::Expired, $watch->expires_at, $watch->free_from)
            : $sighting;
    }

    /**
     * What sources get wrong now and then, and customers would act on: such a change has to be seen twice.
     */
    private static function isDoubtful(NameWatch $watch, Sighting $sighting): bool
    {
        return match ($sighting->stage) {
            WatchStage::Free => ! $sighting->sure,
            WatchStage::Taken, WatchStage::Withheld => $watch->stage !== WatchStage::New,
            default => false,
        };
    }

    private static function news(NameWatch $watch, WatchStage $stage): ?WatchNews
    {
        return match ($stage) {
            WatchStage::Free => WatchNews::Free,
            WatchStage::Expired, WatchStage::Redemption, WatchStage::Deleting => $watch->stage === WatchStage::New ? null : WatchNews::from($stage->value),
            // Only somebody we told that the name might become free has to hear that it won't.
            WatchStage::Taken => $watch->notices()->where('round', $watch->round)->exists() ? WatchNews::Kept : null,
            WatchStage::New, WatchStage::Withheld => null,
        };
    }

    /**
     * The dates of the look, where it has any. A vague one doesn't move those of a name that is on its way out: it can't
     * tell whether somebody renewed it.
     */
    private static function date(NameWatch $watch, Sighting $sighting): void
    {
        if ($sighting->vague && $watch->stage !== WatchStage::Taken) {
            return;
        }

        if ($sighting->expiresAt !== null || ($sighting->stage === WatchStage::Taken && ! $sighting->vague)) {
            $watch->fill(['expires_at' => $sighting->expiresAt, 'free_from' => $sighting->freeFrom]);
        }
    }

    /**
     * Writes to the customer, unless they have had this email in this round.
     */
    private function tell(NameWatch $watch, WatchNews $news): void
    {
        $first = NameWatchNotice::query()->insertOrIgnore([
            'name_watch_id' => $watch->id,
            'round' => $watch->round,
            'kind' => $news->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $reader = $first === 1 ? $watch->reader() : null;

        if ($reader !== null) {
            $letter = WatchedNameNews::about($watch, $news);
            DB::afterCommit(fn () => $reader->notify($letter));
        }
    }
}
