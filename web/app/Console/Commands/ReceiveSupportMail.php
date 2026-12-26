<?php

namespace App\Console\Commands;

use App\Helpdesk\Inbound\SupportMailbox;
use Illuminate\Console\Command;

/**
 * Hands one raw email to the support mailbox (P58): from a file, or from standard input as a mail server pipes it. P62
 * delivers the support address's mail this way or through an endpoint that calls SupportMailbox::receive() the same.
 */
class ReceiveSupportMail extends Command
{
    protected $signature = 'support:receive-mail {file? : A raw email (.eml); standard input when left out} {--recipient= : The envelope recipient, if the mail server gives it}';

    protected $description = 'File an email to the support address under its request, or open a new one';

    public function handle(SupportMailbox $mailbox): int
    {
        $file = $this->argument('file');
        $raw = is_string($file) && $file !== '' ? @file_get_contents($file) : stream_get_contents(STDIN);

        if (! is_string($raw) || trim($raw) === '') {
            $this->error('No email to read.');

            return self::FAILURE;
        }

        $recipient = $this->option('recipient');
        $outcome = $mailbox->receive($raw, is_string($recipient) && $recipient !== '' ? $recipient : null);

        $this->info(match ($outcome) {
            SupportMailbox::THREADED => 'Added to its request.',
            SupportMailbox::HELD => 'Kept for staff: it carried a request’s address but not from the customer.',
            SupportMailbox::OPENED => 'Opened a new request.',
            SupportMailbox::DUPLICATE => 'Already received: nothing done.',
            default => 'Sent by a machine or by us: nothing done.',
        });

        return self::SUCCESS;
    }
}
