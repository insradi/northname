<?php

namespace App\Demo;

use App\Models\DemoEmail;
use App\Models\User;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\RawMessage;

/**
 * Where a demo's emails end up (P76): in its own mailbox, to be read on the site. None ever leaves, whatever Settings →
 * Email says, because the people who try a demo type in addresses that belong to others.
 */
final class DemoMailbox implements TransportInterface
{
    public function send(RawMessage $message, ?Envelope $envelope = null): SentMessage
    {
        $envelope ??= Envelope::create($message);
        $to = array_map(fn (Address $address): string => mb_strtolower($address->getAddress()), $envelope->getRecipients());

        // Everybody can read this mailbox. What is written to staff stays out of it, above all a link to choose a new password for
        // the admin (P51): `northname owner` gives those on the server.
        if ($message instanceof Email && ! User::query()->where('is_staff', true)->whereIn('email', $to)->exists()) {
            $html = $message->getHtmlBody();
            $text = $message->getTextBody();

            DemoEmail::query()->create([
                'recipient' => implode(', ', array_map(fn (Address $address): string => $address->getAddress(), $envelope->getRecipients())),
                'subject' => (string) $message->getSubject(),
                'html' => is_string($html) ? $html : null,
                'text' => is_string($text) ? $text : null,
                'attachments' => array_map(fn (DataPart $part): string => (string) $part->getFilename(), $message->getAttachments()),
            ]);
        }

        return new SentMessage($message, $envelope);
    }

    public function __toString(): string
    {
        return 'demo';
    }
}
