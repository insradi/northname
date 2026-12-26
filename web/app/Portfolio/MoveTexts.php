<?php

namespace App\Portfolio;

use App\Enums\DomainMoveStatus;
use App\Models\DomainMove;
use App\Support\Localization\LocaleFormat;
use Illuminate\Support\Str;

/**
 * How a move of domains between accounts reads to both sides (P66).
 */
final class MoveTexts
{
    /**
     * @return array{0: string, 1: string} Label and badge tone
     */
    public static function status(DomainMove $move): array
    {
        return match ($move->status) {
            DomainMoveStatus::Held => [__('Waiting for the owners'), 'busy'],
            DomainMoveStatus::Offered => [__('Waiting for an answer'), 'busy'],
            DomainMoveStatus::Accepted => [__('Moved'), 'ok'],
            DomainMoveStatus::Declined => [__('Turned down'), 'muted'],
            DomainMoveStatus::Cancelled => [__('Called off'), 'muted'],
            DomainMoveStatus::Expired => [__('Ran out'), 'muted'],
        };
    }

    /**
     * To whoever the domains are for.
     */
    public static function offer(DomainMove $move): string
    {
        $count = $move->items()->count();

        return trans_choice(':name offers you :count domain|:name offers you :count domains', $count, [
            'name' => self::giver($move),
            'count' => $count,
        ]);
    }

    /**
     * Who offers, by the name they gave themselves. The email goes to whoever they like, so a name that is really an address
     * or an advertisement is left out.
     */
    public static function giver(DomainMove $move): string
    {
        $name = trim((string) ($move->startedBy()->first()->name ?? $move->fromAccount()->first()->name ?? ''));

        return $name === '' || preg_match('#[/:@<>\[\]]|www\.#i', $name) === 1 ? __('Somebody') : Str::limit($name, 60, '…');
    }

    public static function about(DomainMove $move, bool $giver): string
    {
        $until = $move->expires_at === null ? '–' : LocaleFormat::date($move->expires_at);
        $ended = $move->ended_at === null ? '–' : LocaleFormat::date($move->ended_at);

        return match ($move->status) {
            DomainMoveStatus::Held => __('This account waits before a change like this. The offer goes out once its owners have all confirmed it, or when the time is over.'),
            DomainMoveStatus::Offered => $giver
                ? __('They have until :date to answer. Until then the domains stay here and work as before.', ['date' => $until])
                : __('You have until :date to answer.', ['date' => $until]),
            DomainMoveStatus::Accepted => __('The domains moved on :date.', ['date' => $ended]),
            DomainMoveStatus::Declined => __('The offer was turned down on :date. Nothing moved.', ['date' => $ended]),
            DomainMoveStatus::Cancelled => __('The offer was called off on :date. Nothing moved.', ['date' => $ended]),
            DomainMoveStatus::Expired => __('Nobody answered by :date. Nothing moved.', ['date' => $until]),
        };
    }
}
