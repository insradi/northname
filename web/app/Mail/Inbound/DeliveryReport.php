<?php

namespace App\Mail\Inbound;

use App\Helpdesk\Inbound\MimePart;

/**
 * A mail server's word that a message didn't arrive (RFC 3464), read for what we need: which mailbox refused it, whether
 * for good, what it said, and the ID of the message it is about. Amazon SES tells the same through SNS (SesFeedback);
 * every other mail server writes such an email to the sender's address.
 */
final readonly class DeliveryReport
{
    /**
     * @param  list<array{address: string, permanent: bool, detail: string}>  $failures
     */
    private function __construct(
        public array $failures,
        public ?string $messageId,
    ) {}

    /**
     * Null for any other email. A report that a message is only delayed has no failures.
     */
    public static function parse(string $raw): ?self
    {
        $message = MimePart::parse($raw);

        if ($message->mimeType() !== 'multipart/report' || ! in_array(strtolower($message->parameter('content-type', 'report-type') ?? 'delivery-status'), ['delivery-status', ''], true)) {
            return null;
        }

        $failures = [];
        $messageId = null;

        foreach ($message->parts() as $part) {
            if (in_array($part->mimeType(), ['message/delivery-status', 'message/global-delivery-status'], true)) {
                $failures = self::failures($part->text());
            } elseif (in_array($part->mimeType(), ['message/rfc822', 'text/rfc822-headers', 'message/global', 'message/global-headers'], true)) {
                $messageId = preg_match('/<([^<>\s]+)>/', (string) MimePart::parse($part->text())->header('message-id'), $id) === 1 ? $id[1] : null;
            }
        }

        return new self($failures, $messageId);
    }

    /**
     * One block for the message, then one for each recipient, with empty lines between them.
     *
     * @return list<array{address: string, permanent: bool, detail: string}>
     */
    private static function failures(string $text): array
    {
        $failures = [];

        foreach (preg_split('/\n\s*\n/', str_replace("\r\n", "\n", trim($text))) ?: [] as $block) {
            $about = MimePart::parse(trim($block)."\n\n");
            $address = trim((string) preg_replace('/^[^;]*;/', '', $about->header('original-recipient') ?? $about->header('final-recipient') ?? ''), " <>\t");

            if ($address === '' || strtolower((string) $about->header('action')) !== 'failed') {
                continue;
            }

            $status = (string) $about->header('status');
            $said = trim((string) preg_replace('/^[^;]*;/', '', (string) $about->header('diagnostic-code')));
            $failures[] = [
                'address' => mb_strtolower($address),
                'permanent' => ! str_starts_with($status, '4'),
                'detail' => trim($said !== '' ? $said : $status),
            ];
        }

        return $failures;
    }
}
