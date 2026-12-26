<?php

namespace App\MailForwarding;

use App\Enums\MailPauseReason;
use App\Enums\MailVerdict;
use App\Models\MailAlias;
use App\Models\MailDestination;
use App\Support\Localization\LocaleFormat;

/**
 * How email forwarding reads in the client area and in emails (P62), in the reader's language. Badges are [label, tone],
 * as in App\ClientArea\Labels.
 */
final class ForwardTexts
{
    /**
     * An address with its domain in its own letters.
     */
    public static function address(MailAlias $alias): string
    {
        return $alias->local_part.'@'.LocaleFormat::domain($alias->domain()->firstOrFail()->name);
    }

    /**
     * @return array{0: string, 1: string}|null Null when all is well: the mailboxes speak for themselves
     */
    public static function aliasStatus(MailAlias $alias): ?array
    {
        return match (true) {
            ! $alias->enabled => [__('Off'), 'muted'],
            $alias->paused_at !== null => [__('Paused'), 'bad'],
            default => null,
        };
    }

    /**
     * @return array{0: string, 1: string}
     */
    public static function mailboxStatus(MailDestination $destination): array
    {
        return match (true) {
            $destination->stopped_at !== null => [__('Said no'), 'bad'],
            $destination->paused_at !== null => [__('Paused'), 'bad'],
            $destination->confirmed_at === null => [__('Waiting for a yes'), 'busy'],
            // Whether anything goes there also depends on the address.
            default => [__('Confirmed'), 'ok'],
        };
    }

    /**
     * What the customer can do about it; null when there is nothing to do.
     */
    public static function mailboxHelp(MailDestination $destination): ?string
    {
        return match (true) {
            $destination->stopped_at !== null => __('Whoever reads :address doesn’t want email from here. They can change that with the link in our email.', ['address' => $destination->address]),
            $destination->paused_at !== null => self::pauseReason($destination->pause_reason ?? MailPauseReason::Bounces, $destination->address),
            // Somebody else has had us write there today too (Destinations::ask).
            $destination->confirmed_at === null && $destination->asked_at === null => __('We have sent the link to :address several times today. Look in its spam folder too, or try again tomorrow.', ['address' => $destination->address]),
            $destination->confirmed_at === null => __('We have sent a link to :address. Email goes there once it is opened and confirmed.', ['address' => $destination->address]),
            default => null,
        };
    }

    public static function pauseReason(MailPauseReason $reason, string $address): string
    {
        return match ($reason) {
            MailPauseReason::Bounces => __(':address refuses the email we send there. Check that the mailbox exists and isn’t full, then try again.', ['address' => $address]),
            MailPauseReason::Complaints => __('Forwarded email was marked as spam at :address. That harms the delivery of everybody’s email, ours included. Delete unwanted email there instead of marking it as spam, then try again.', ['address' => $address]),
            MailPauseReason::Spam => __('Most of the email to :address looked like spam. Use separate addresses instead of one that takes every name, then try again.', ['address' => $address]),
            MailPauseReason::Staff => __('We have paused this address. Ask us why through support.'),
        };
    }

    /**
     * What the filter or a mail server said: the filter's in the reader's language, a server's as it came.
     */
    public static function detail(?string $detail): ?string
    {
        return preg_match('/^Spam score (-?[0-9.]+)$/D', (string) $detail, $score) === 1 ? __('Spam score :score', ['score' => $score[1]]) : $detail;
    }

    /**
     * @return array{0: string, 1: string}
     */
    public static function verdict(MailVerdict $verdict): array
    {
        return match ($verdict) {
            MailVerdict::Forwarded => [__('Forwarded'), 'ok'],
            MailVerdict::Marked => [__('Forwarded, looked like spam'), 'busy'],
            MailVerdict::Refused => [__('Refused as spam'), 'muted'],
            MailVerdict::Failed => [__('Not forwarded'), 'bad'],
            MailVerdict::Bounced => [__('Refused by the mailbox'), 'bad'],
            MailVerdict::Complained => [__('Marked as spam in the mailbox'), 'bad'],
            MailVerdict::Loop => [__('Stopped, it was going in a circle'), 'muted'],
            MailVerdict::Held => [__('Held back'), 'muted'],
        };
    }
}
