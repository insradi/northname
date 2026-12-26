<?php

namespace App\Mail\Ses;

use App\Mail\DeliveryFeedback;
use App\MailForwarding\ForwardFeedback;
use App\Settings\Groups\EmailSettings;
use App\Support\Audit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * What Amazon SES says after sending (P44), delivered by SNS to /mail/webhooks/ses:
 *
 * - **Bounce:** the mail log row becomes "bounced". A permanent bounce also flags the address as undeliverable, and
 *   staff are told, so the customer can be asked for a working one. A temporary bounce only goes in the log.
 * - **Complaint:** the recipient marked the email as spam. Flagged like a permanent bounce.
 * - **Delivery:** the receiving server took it. Only the log changes.
 *
 * What we forwarded for customers (P62) is told apart by its sender's address and goes to ForwardFeedback: there it is
 * about their mailboxes, not about ours.
 *
 * Only messages SNS signed, for the topic in Settings → Email, are acted on. A subscription to that topic is confirmed
 * by itself. SES's own notifications (`notificationType`) and configuration-set events (`eventType`) are both read.
 */
class SesFeedback
{
    public const IGNORED = 'ignored';

    public const REFUSED = 'refused';

    public const NOT_SET_UP = 'not_set_up';

    public const HANDLED = 'handled';

    /** Amazon gives up on a message within the hour, unless told otherwise. */
    private const FRESH_SECONDS = 86400;

    public function __construct(
        private readonly SnsVerifier $verifier,
        private readonly EmailSettings $settings,
        private readonly DeliveryFeedback $feedback,
        private readonly ForwardFeedback $forwards,
    ) {}

    /**
     * @return string One of the constants above: what happened, for the response and the tests
     */
    public function receive(string $body): string
    {
        $message = json_decode($body, true);

        if (! is_array($message) || SnsVerifier::text($message, 'Type') === '') {
            return self::REFUSED;
        }

        /** @var array<string, mixed> $message */
        $topic = $this->settings->sesTopicArn();

        if ($topic === null) {
            return self::NOT_SET_UP;
        }

        if (SnsVerifier::text($message, 'TopicArn') !== $topic || ! $this->verifier->verify($message)) {
            return self::REFUSED;
        }

        // Its time and its number are signed too. What is old, or has been here before, is somebody sending it again (P51).
        $sentAt = strtotime(SnsVerifier::text($message, 'Timestamp'));
        $seen = 'sns-message:'.sha1(SnsVerifier::text($message, 'MessageId'));

        if ($sentAt === false || abs(now()->getTimestamp() - $sentAt) > self::FRESH_SECONDS || Cache::has($seen)) {
            return self::IGNORED;
        }

        $done = match (SnsVerifier::text($message, 'Type')) {
            'SubscriptionConfirmation' => $this->confirm($message),
            'Notification' => $this->notification(SnsVerifier::text($message, 'Message')),
            default => self::IGNORED,
        };

        if ($done !== self::REFUSED) {
            Cache::put($seen, true, 2 * self::FRESH_SECONDS);
        }

        return $done;
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function confirm(array $message): string
    {
        $url = SnsVerifier::text($message, 'SubscribeURL');

        if (! SnsVerifier::trustedUrl($url)) {
            return self::REFUSED;
        }

        try {
            Http::timeout(10)->get($url)->throw();
        } catch (Throwable) {
            // SNS repeats the confirmation request; a later one can succeed.
            return self::REFUSED;
        }

        Audit::record('mail.sns_subscribed', null, ['topic' => SnsVerifier::text($message, 'TopicArn')]);
        DeliveryFeedback::tellStaff('Amazon SES notifications are connected', 'This site now receives bounce, complaint and delivery notifications from SNS topic '.SnsVerifier::text($message, 'TopicArn').'.');

        return self::HANDLED;
    }

    private function notification(string $payload): string
    {
        $event = json_decode($payload, true);

        if (! is_array($event)) {
            return self::IGNORED;
        }

        $type = is_string($event['notificationType'] ?? null) ? $event['notificationType'] : ($event['eventType'] ?? null);
        $mail = is_array($event['mail'] ?? null) ? $event['mail'] : [];
        $messageId = is_string($mail['messageId'] ?? null) ? $mail['messageId'] : null;
        $forwarded = ForwardFeedback::token(is_string($mail['source'] ?? null) ? $mail['source'] : null);

        return match ($type) {
            'Bounce' => $this->bounce(is_array($event['bounce'] ?? null) ? $event['bounce'] : [], $messageId, $forwarded),
            'Complaint' => $this->complaint(is_array($event['complaint'] ?? null) ? $event['complaint'] : [], $messageId, $forwarded),
            'Delivery' => $this->delivery(is_array($event['delivery'] ?? null) ? $event['delivery'] : [], $messageId, $forwarded),
            default => self::IGNORED,
        };
    }

    /**
     * @param  array<array-key, mixed>  $bounce
     */
    private function bounce(array $bounce, ?string $messageId, ?string $forwarded): string
    {
        $type = is_string($bounce['bounceType'] ?? null) ? $bounce['bounceType'] : 'Undetermined';
        $subType = is_string($bounce['bounceSubType'] ?? null) ? $bounce['bounceSubType'] : '';
        $permanent = $type === 'Permanent';

        foreach ($this->recipients($bounce['bouncedRecipients'] ?? null) as $address => $recipient) {
            $diagnostic = is_string($recipient['diagnosticCode'] ?? null) ? $recipient['diagnosticCode'] : '';
            $detail = trim("{$type} bounce".($subType !== '' ? " ({$subType})" : '').($diagnostic !== '' ? ": {$diagnostic}" : ''));

            if ($forwarded === null) {
                $this->feedback->bounced($address, $permanent, $detail, $messageId);
            } elseif ($subType !== 'AutoReply') {
                // An out-of-office note isn't a refusal, though SES calls it a bounce.
                $this->forwards->bounced($forwarded, $permanent, $diagnostic !== '' ? $diagnostic : $detail);
            }
        }

        return self::HANDLED;
    }

    /**
     * @param  array<array-key, mixed>  $complaint
     */
    private function complaint(array $complaint, ?string $messageId, ?string $forwarded): string
    {
        $kind = is_string($complaint['complaintFeedbackType'] ?? null) ? $complaint['complaintFeedbackType'] : 'not given';
        $detail = "Marked as spam by the recipient (feedback type: {$kind})";

        foreach (array_keys($this->recipients($complaint['complainedRecipients'] ?? null)) as $address) {
            $forwarded === null
                ? $this->feedback->complained($address, $detail, $messageId)
                : $this->forwards->complained($forwarded, $detail);
        }

        return self::HANDLED;
    }

    /**
     * @param  array<array-key, mixed>  $delivery
     */
    private function delivery(array $delivery, ?string $messageId, ?string $forwarded): string
    {
        $response = is_string($delivery['smtpResponse'] ?? null) ? $delivery['smtpResponse'] : '';

        foreach (is_array($delivery['recipients'] ?? null) && $forwarded === null ? $delivery['recipients'] : [] as $address) {
            if (is_string($address)) {
                $this->feedback->delivered(mb_strtolower($address), $response === '' ? 'Delivered' : "Delivered: {$response}", $messageId);
            }
        }

        return self::HANDLED;
    }

    /**
     * @return array<string, array<array-key, mixed>> Address => SES's details
     */
    private function recipients(mixed $list): array
    {
        $recipients = [];

        foreach (is_array($list) ? $list : [] as $recipient) {
            if (is_array($recipient) && is_string($recipient['emailAddress'] ?? null) && $recipient['emailAddress'] !== '') {
                $recipients[mb_strtolower($recipient['emailAddress'])] = $recipient;
            }
        }

        return $recipients;
    }
}
