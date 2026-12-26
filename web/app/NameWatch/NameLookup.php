<?php

namespace App\NameWatch;

use App\Demo\Demo;
use App\Enums\RegistryBackend as BackendName;
use App\Enums\WatchStage;
use App\Models\Tld;
use App\NameWatch\Rdap\RdapClient;
use App\NameWatch\Rdap\RdapRecord;
use App\Registry\Ax\AxWhois;
use App\Registry\BackendManager;
use App\Registry\Data\Availability;
use App\Registry\RegistryError;
use App\Settings\Groups\RegistrySettings;
use App\Settings\MissingSettingException;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Looks at names somebody else has (P65), from two sides:
 *
 * - **the public record** (RDAP, or whois for .ax): whether anybody has the name, when it expires, whether it is being
 *   deleted. Only status and dates are read, never who has it;
 * - **our own connection** to the registry, the one an order goes through: it knows only whether the name can be
 *   registered now. It is asked when the public record no longer has the name, when the name's time has come, or when
 *   there is no public record to ask, so most looks cost it nothing.
 *
 * "Free" sends a customer off to order, so it is never a guess: our own connection has to say it, and either the public
 * record agrees, or the name's time has come, or the next look says the same (Sighting::$sure).
 *
 * While a connection is in its sandbox, the public record speaks of another world and isn't asked.
 */
class NameLookup
{
    /** Traficom and whois.ax keep Finnish time. */
    public const FINNISH = 'Europe/Helsinki';

    /** For so many days a registry takes back a renewal it made by itself, when the registrar gives the name up. */
    private const TAKEN_BACK_DAYS = 50;

    public function __construct(
        private readonly BackendManager $backends,
        private readonly RdapClient $rdap,
        private readonly AxWhois $ax,
        private readonly QuestionBudget $budget,
        private readonly RegistrySettings $settings,
    ) {}

    /**
     * How many names our connection takes in one question.
     */
    public static function together(BackendName $backend): int
    {
        return $backend === BackendName::FiEpp ? 5 : 1;
    }

    /**
     * @param  array<string, bool>  $names  Names with this ending => whether its time has come by the dates we have
     * @return array<string, Sighting|string> What was seen of each, or why nothing could be
     */
    public function look(Tld $tld, array $names): array
    {
        $seen = [];

        if ($tld->backend === BackendName::AxManual) {
            foreach ($names as $name => $due) {
                $seen[$name] = $this->inWhois($name, $due);
            }

            return $seen;
        }

        $records = [];
        $why = [];
        $ask = [];

        foreach ($names as $name => $due) {
            try {
                $records[$name] = $this->publicRecord($tld, $name);
            } catch (NothingLearned $nothing) {
                $records[$name] = null;
                $why[$name] = $nothing->getMessage();
            }

            if ($due || $records[$name] === null || ! $records[$name]->registered) {
                $ask[] = $name;
            }
        }

        [$answers, $silence] = $this->ask($tld, $ask);

        foreach ($names as $name => $due) {
            $answer = $answers[$name] ?? null;
            // Asked, and it wouldn't say: as good as no answer, but it told us why.
            $mute = $answer?->unknown === true;

            $seen[$name] = $this->conclude($tld, $records[$name], $mute ? null : $answer, $due)
                ?? trim(($why[$name] ?? '').' '.($mute ? $answer->reason : $silence));
        }

        return $seen;
    }

    /**
     * .ax has whois for both sides, so "not found" counts at once only when the name's time has come.
     */
    private function inWhois(string $name, bool $due): Sighting|string
    {
        if (! $this->budget->take(BackendName::AxManual->value)) {
            return 'whois.ax has been asked enough for now.';
        }

        try {
            $record = $this->ax->lookup($name);
        } catch (Throwable $error) {
            return self::reason($error);
        }

        if (! $record->registered) {
            return new Sighting(WatchStage::Free, sure: $due);
        }

        // Whois has the day only, and until that day is over the name is its holder's.
        $over = $record->expiresAt?->endOfDay()->isPast() === true;

        return new Sighting($over ? WatchStage::Expired : WatchStage::Taken, $record->expiresAt, $record->availableAt);
    }

    /**
     * @return RdapRecord|null Null when this ending has none we may ask
     *
     * @throws NothingLearned
     */
    private function publicRecord(Tld $tld, string $name): ?RdapRecord
    {
        return $this->isLive($tld->backend) && $this->rdap->covers($tld->name) ? $this->rdap->domain($name, $tld->name) : null;
    }

    private function isLive(BackendName $backend): bool
    {
        // The registry of a demo is no part of this world either (P76).
        return ! Demo::on() && match ($backend) {
            BackendName::FiEpp => ! $this->settings->fiEppSandbox(),
            BackendName::Dynadot => ! $this->settings->dynadotSandbox(),
            BackendName::AxManual, BackendName::Ovh => true,
        };
    }

    /**
     * @param  list<string>  $names
     * @return array{0: array<string, Availability>, 1: string} What our connection answered, and why the rest has no answer
     */
    private function ask(Tld $tld, array $names): array
    {
        if ($names === []) {
            return [[], ''];
        }

        if (! $this->budget->take($tld->backend->value)) {
            return [[], "The registry of .{$tld->name} has been asked enough for now."];
        }

        try {
            return [$this->backends->for($tld->backend)->check($names), "The registry of .{$tld->name} gave no answer."];
        } catch (Throwable $error) {
            return [[], self::reason($error)];
        }
    }

    /**
     * What both sides together mean; null when neither says anything.
     */
    private function conclude(Tld $tld, ?RdapRecord $record, ?Availability $answer, bool $due): ?Sighting
    {
        if ($answer?->available === true) {
            return new Sighting(WatchStage::Free, sure: $due || $record?->registered === false, premium: $answer->premium);
        }

        if ($record?->registered === true) {
            return $this->stage($tld, $record);
        }

        if ($answer === null) {
            return null;
        }

        // Nobody has it, and yet it can't be registered. Without a public record, all we know is that it isn't free.
        return $record === null ? new Sighting(WatchStage::Taken, vague: true) : new Sighting(WatchStage::Withheld);
    }

    private function stage(Tld $tld, RdapRecord $record): Sighting
    {
        $expires = $record->expiresAt;

        // .fi has no redemption (Act 917/2014 § 169): whatever the record calls it, a name past its day can be renewed for a
        // month, and then it is free.
        if ($tld->backend === BackendName::FiEpp && $expires?->isPast() === true) {
            return new Sighting(WatchStage::Expired, $expires, self::freeFrom($tld, $expires));
        }

        // While a name can still be restored, some servers say "pending delete" beside it.
        if ($record->is('redemptionperiod', 'pendingrestore')) {
            return new Sighting(WatchStage::Redemption);
        }

        if ($record->is('pendingdelete')) {
            return new Sighting(WatchStage::Deleting);
        }

        if ($record->is('reserved')) {
            return new Sighting(WatchStage::Withheld);
        }

        if ($expires === null) {
            return new Sighting(WatchStage::Taken);
        }

        if ($expires->isPast()) {
            return new Sighting(WatchStage::Expired, $expires);
        }

        return $this->lapsed($record, $expires) ?? new Sighting(WatchStage::Taken, $expires, self::freeFrom($tld, $expires));
    }

    /**
     * Most registries renew a name by themselves when its time is up, and take that back if the registrar gives it up. In
     * between, the registry's record looks like any other. Whether its holder has paid, only the registrar knows: when its
     * own record says that the name ran out, it did.
     */
    private function lapsed(RdapRecord $record, CarbonImmutable $expires): ?Sighting
    {
        $before = $expires->subYearNoOverflow();
        $lately = $before->isPast() && $before->gt(now()->subDays(self::TAKEN_BACK_DAYS));

        // A name registered then for its first year hasn't been renewed by anybody.
        if (! $lately || $record->registrar === null || $record->registeredAt?->gt($before->subDay()) === true) {
            return null;
        }

        try {
            $theirs = $this->rdap->registrarExpiry($record->registrar);
        } catch (NothingLearned) {
            $theirs = null;
        }

        return match (true) {
            $theirs?->isFuture() === true => null,
            // Its date is the one from before the registry's own renewal: nobody has paid for the new year.
            $theirs !== null && abs($theirs->diffInDays($before)) < 3 => new Sighting(WatchStage::Expired, $theirs),
            default => new Sighting(WatchStage::Taken, $expires, vague: true),
        };
    }

    /**
     * Traficom gives a name free a month after it expired, to the minute (whois.fi's "available"). Elsewhere it is up to
     * the registrar when it gives a name up, and nobody can tell in advance.
     */
    private static function freeFrom(Tld $tld, CarbonImmutable $expires): ?CarbonImmutable
    {
        return $tld->backend === BackendName::FiEpp ? $expires->setTimezone(self::FINNISH)->addMonthNoOverflow()->utc() : null;
    }

    /**
     * Registry errors are written for staff and never hold a secret; of anything else only the kind is told.
     */
    private static function reason(Throwable $error): string
    {
        if ($error instanceof RegistryError || $error instanceof MissingSettingException) {
            return $error->getMessage();
        }

        report($error);

        return 'The look failed ('.class_basename($error).').';
    }
}
