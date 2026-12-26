<?php

namespace Northname\EppWorker\Epp\Commands;

use Northname\EppWorker\Epp\ResultCodes;
use Northname\EppWorker\Epp\Session;
use Northname\EppWorker\Epp\Traficom\FiContact;
use Northname\EppWorker\Epp\Xml;
use Northname\EppWorker\JobFailure;
use Northname\EppWorker\StateStore;

/**
 * Registrant contacts at Traficom. The registry assigns contact IDs itself (it ignores the one sent: "NNP26T1H"
 * became "C5195177"), so the worker remembers which record it made for which Northname contact, and server stores
 * the same pairs from the job results.
 */
final class Contacts
{
    public function __construct(
        private readonly Session $session,
        private readonly StateStore $state,
    ) {}

    /**
     * The registry ID of an up-to-date registrant record for this contact: reused as it is, updated when the contact
     * changed since, or created.
     *
     * @param  array<array-key, mixed>  $wire
     * @return array{contact_id: int, handle: string}
     *
     * @throws JobFailure
     */
    public function registrant(array $wire): array
    {
        $contact = FiContact::fromWire($wire);

        if ($contact->contactId === null) {
            throw JobFailure::needsHuman('contact_incomplete', 'The registrant contact has no Northname ID, so its registry record could not be tracked. Nothing was sent to Traficom.');
        }

        $fingerprint = $contact->fingerprint();
        $known = $this->state->contactRecord($contact->contactId);
        $fromServer = is_string($wire['registry_handle'] ?? null) && $wire['registry_handle'] !== '' ? $wire['registry_handle'] : null;
        $handle = $fromServer ?? $known['handle'] ?? null;

        if ($handle !== null && $known !== null && $known['handle'] === $handle && $known['fingerprint'] === $fingerprint) {
            return ['contact_id' => $contact->contactId, 'handle' => $handle];
        }

        if ($handle !== null) {
            $this->update($handle, $contact);
        } else {
            $handle = $this->create($contact);
        }

        $this->state->rememberContact($contact->contactId, $handle, $fingerprint);

        return ['contact_id' => $contact->contactId, 'handle' => $handle];
    }

    private function create(FiContact $contact): string
    {
        // Traficom replaces this ID with its own, but the element is required.
        $response = $this->session->command(fn (string $transactionId): string => Xml::command(
            '<create><contact:create xmlns:contact="'.Xml::NS_CONTACT.'"><contact:id>NN'.$contact->contactId.'</contact:id>'
            .$contact->xml(withRole: true)
            .'</contact:create></create>',
            $transactionId,
        ), 'contact:create');

        if (! $response->succeeded()) {
            throw $this->refused(ResultCodes::failure($response, 'contact:create'));
        }

        $handle = trim($response->text('/epp:epp/epp:response/epp:resData/contact:creData/contact:id'));

        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $handle) !== 1) {
            throw JobFailure::needsHuman('epp_bad_response', 'Traficom created the contact but did not return a usable contact ID.');
        }

        return $handle;
    }

    private function update(string $handle, FiContact $contact): void
    {
        // Traficom wants the whole record in <contact:chg>: "Contact type missing" otherwise.
        $response = $this->session->command(fn (string $transactionId): string => Xml::command(
            '<update><contact:update xmlns:contact="'.Xml::NS_CONTACT.'"><contact:id>'.Xml::escape($handle).'</contact:id>'
            .'<contact:chg>'.$contact->xml(withRole: false).'</contact:chg>'
            .'</contact:update></update>',
            $transactionId,
        ), 'contact:update');

        if (! $response->succeeded()) {
            throw $this->refused(ResultCodes::failure($response, 'contact:update'));
        }
    }

    /**
     * Traficom validates contact data itself (identity codes, business IDs, phone numbers). Its refusals are about
     * the data, so staff fix the contact; nothing is refunded and nothing retried blindly.
     */
    private function refused(JobFailure $failure): JobFailure
    {
        if ($failure->kind === JobFailure::RETRYABLE) {
            return $failure;
        }

        return JobFailure::needsHuman('contact_refused', $failure->getMessage().' Check the registrant contact (identity code, business ID, phone, postcode) and retry.');
    }
}
