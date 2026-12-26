<?php

namespace App\ClientArea;

use App\Enums\RegistryBackend;
use App\Models\Contact;
use App\Models\Order;
use App\Models\User;
use App\Notifications\VerifyHolderEmail;
use App\Support\Audit;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

/**
 * A .fi or .ax holder's email must work: the registries send legal notices there, and M68 § 3.4 has the registrar check
 * it (P53). An address that is the customer's own verified sign-in address counts as checked; any other gets a link.
 */
class HolderEmails
{
    /** How long the link works. */
    public const LINK_DAYS = 30;

    /**
     * After an order: checks the holder's email if the order has a .fi or .ax name.
     */
    public function checkForOrder(Order $order, User $customer): void
    {
        $contact = $order->contact()->first();
        $national = $order->items()->whereHas('tld', fn ($query) => $query->whereIn('backend', [
            RegistryBackend::FiEpp->value,
            RegistryBackend::AxManual->value,
        ]))->exists();

        if ($contact !== null && $national) {
            $this->check($contact, $customer);
        }
    }

    public function check(Contact $contact, User $customer): void
    {
        if ($contact->email_verified_at !== null) {
            return;
        }

        if (mb_strtolower(trim($contact->email)) === mb_strtolower((string) $customer->email) && $customer->hasVerifiedEmail()) {
            self::markVerified($contact);

            return;
        }

        $this->send($contact, $customer->preferredLocale(), $customer);
    }

    /**
     * Sends the confirmation link to the holder's address, in the given language: after an order, or after staff
     * changed the address (HolderDetails::correctByStaff).
     */
    public function send(Contact $contact, string $locale, ?User $actor = null): void
    {
        Notification::route('mail', $contact->email)
            ->notify((new VerifyHolderEmail($this->link($contact)))->locale($locale));
        Audit::record('contact.email_check_sent', $actor, ['contact' => $contact->id], $contact->account_id);
    }

    public function link(Contact $contact): string
    {
        return URL::temporarySignedRoute('holder-email.show', now()->addDays(self::LINK_DAYS), [
            'contact' => $contact->id,
            // A changed address makes the old link useless.
            'hash' => sha1(mb_strtolower(trim($contact->email))),
        ]);
    }

    public function verify(Contact $contact): void
    {
        if ($contact->email_verified_at === null) {
            self::markVerified($contact);
            Audit::record('contact.email_verified', null, ['contact' => $contact->id], $contact->account_id);
        }
    }

    /**
     * Not a change of the details, so updated_at stays (DynadotContacts sends a contact again when it moves).
     */
    private static function markVerified(Contact $contact): void
    {
        Contact::withoutTimestamps(fn () => $contact->update(['email_verified_at' => now()]));
    }
}
