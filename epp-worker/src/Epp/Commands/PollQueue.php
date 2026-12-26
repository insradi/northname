<?php

namespace Northname\EppWorker\Epp\Commands;

use DOMElement;
use Northname\EppWorker\Epp\RegistryTime;
use Northname\EppWorker\Epp\ResultCodes;
use Northname\EppWorker\Epp\Session;
use Northname\EppWorker\Epp\Xml;
use Northname\EppWorker\JobFailure;

/**
 * Traficom's message queue (RFC 5730 <poll>, EPP_interface.pdf §3.4): notices about objects of this account, such
 * as "Domain created" or "Contact updated", with the object's name. A message stays until it is acknowledged.
 */
final class PollQueue
{
    public function __construct(private readonly Session $session) {}

    /**
     * The oldest message, without removing it.
     *
     * @return array{message_id: string, queued_at: string|null, text: string, object: string|null, remaining: int|null}|null
     *
     * @throws JobFailure
     */
    public function next(): ?array
    {
        $response = $this->session->command(fn (string $transactionId): string => Xml::command('<poll op="req"/>', $transactionId), 'poll req');

        if ($response->code() === 1300) {
            return null;
        }

        if ($response->code() !== 1301) {
            throw ResultCodes::failure($response, 'poll req');
        }

        $queue = $response->first('/epp:epp/epp:response/epp:msgQ');
        $id = $queue instanceof DOMElement ? $queue->getAttribute('id') : '';

        if (! $queue instanceof DOMElement || preg_match('/^[A-Za-z0-9._:-]{1,100}$/', $id) !== 1) {
            throw JobFailure::retryable('epp_bad_response', 'Traficom sent a poll message without a usable ID.', 300);
        }

        $object = trim($response->text('/epp:epp/epp:response/epp:resData//*[local-name()="name"]'));
        $count = $queue->getAttribute('count');

        // Domain names are case-insensitive; contact IDs such as C5195177 keep their case.
        if (str_contains($object, '.')) {
            $object = strtolower($object);
        }

        return [
            'message_id' => $id,
            'queued_at' => RegistryTime::wire($response->text('/epp:epp/epp:response/epp:msgQ/epp:qDate')),
            'text' => mb_substr(trim($response->text('/epp:epp/epp:response/epp:msgQ/epp:msg')), 0, 500),
            'object' => $object === '' ? null : mb_substr($object, 0, 253),
            'remaining' => ctype_digit($count) ? (int) $count : null,
        ];
    }

    /**
     * @throws JobFailure
     */
    public function acknowledge(string $messageId): void
    {
        $response = $this->session->command(fn (string $transactionId): string => Xml::command(
            '<poll op="ack" msgID="'.Xml::escape($messageId).'"/>',
            $transactionId,
        ), 'poll ack');

        // 2303: already gone, which is what acknowledging wanted.
        if (! $response->succeeded() && $response->code() !== 2303) {
            throw ResultCodes::failure($response, 'poll ack');
        }
    }
}
