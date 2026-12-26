<?php

namespace App\Mail;

use App\Enums\MailStatus;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Throwable;

/**
 * The transport every email goes through (P44), wrapped around the real one (SMTP, or the log): it holds what may not
 * be delivered here (DeliveryRules), sends the rest, and writes each outcome to the mail log, failures included, before
 * the error goes on to the queue as before.
 */
final class GuardedTransport implements TransportInterface
{
    public function __construct(
        private readonly TransportInterface $inner,
        private readonly string $innerName,
        private readonly MailRecorder $recorder,
        private readonly DeliveryRules $rules,
        private readonly MailContext $context,
    ) {}

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $recipients = $this->recipients($message, $envelope);

        if (! $this->rules->allows($recipients, $this->context->of($message)['notification'])) {
            $this->recorder->record($message, $recipients, $this->innerName, MailStatus::Held);

            return null;
        }

        try {
            $sent = $this->inner->send($message, $envelope);
        } catch (Throwable $error) {
            $this->recorder->record($message, $recipients, $this->innerName, MailStatus::Failed, error: $error);

            throw $error;
        }

        $this->recorder->record($message, $recipients, $this->innerName, in_array($this->innerName, ['log', 'demo'], true) ? MailStatus::Logged : MailStatus::Sent, $sent);

        return $sent;
    }

    public function __toString(): string
    {
        return 'northname+'.$this->inner;
    }

    /**
     * @return list<string>
     */
    private function recipients(RawMessage $message, ?Envelope $envelope): array
    {
        $addresses = $envelope?->getRecipients() ?? ($message instanceof Email ? [...$message->getTo(), ...$message->getCc(), ...$message->getBcc()] : []);

        return array_values(array_unique(array_map(fn (Address $address): string => mb_strtolower($address->getAddress()), $addresses)));
    }
}
