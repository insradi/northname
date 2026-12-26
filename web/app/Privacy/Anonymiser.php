<?php

namespace App\Privacy;

use App\Enums\SupportTicketStatus;
use App\Models\Account;
use App\Models\AccountRecovery;
use App\Models\BulkRun;
use App\Models\Cart;
use App\Models\Contact;
use App\Models\ContactRegistryHandle;
use App\Models\CustomerNoticeDelivery;
use App\Models\DataConfirmation;
use App\Models\DelayedChange;
use App\Models\Domain;
use App\Models\DomainMove;
use App\Models\SupportTicket;
use App\Models\TransferAwayRequest;
use App\Models\UndeliverableEmail;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Removes a person from Northname's records while keeping the rows others point to (P57): the user, an account whose
 * last member left, a holder nobody uses. Orders, invoices and payments keep pointing to the anonymised rows; the
 * bookkeeping they belong to has its own rule (Rules\BillingRecords).
 */
class Anonymiser
{
    public function user(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $email = mb_strtolower((string) $user->email);

            $user->forceFill([
                'name' => 'Deleted user',
                'email' => 'deleted-'.$user->id.'@anonymised.invalid',
                'password' => Str::random(64),
                'remember_token' => null,
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'email_verified_at' => null,
                'last_login_ip' => null,
                'anonymised_at' => now(),
            ])->save();

            AccountRecovery::query()->where('user_id', $user->id)->delete();
            UndeliverableEmail::query()->where('address', $email)->delete();
            // Domains offered to them (P66): the other side keeps the record, without whom it was for.
            DomainMove::query()->where('to_email', $email)->update(['to_email' => null]);
            // That their accounts were told a notice (P56) stays, without the address.
            CustomerNoticeDelivery::query()->where('email', $email)->update(['email' => null, 'user_id' => null]);
            DB::table('sessions')->where('user_id', $user->id)->delete();
            DB::table('password_reset_tokens')->where('email', $email)->delete();

            Audit::record('user.anonymised', null, ['user' => $user->id]);
        });
    }

    public function account(Account $account): void
    {
        DB::transaction(function () use ($account): void {
            foreach ($account->contacts()->withTrashed()->get() as $contact) {
                $this->contact($contact);
            }

            Cart::query()->where('account_id', $account->id)->delete();
            BulkRun::query()->where('account_id', $account->id)->delete();
            $account->nameWatches()->delete();
            DataConfirmation::query()->where('account_id', $account->id)->delete();
            // Its support requests close, so their own period starts (Rules\SupportRequests); nobody is emailed.
            SupportTicket::query()
                ->where('account_id', $account->id)
                ->where('status', '!=', SupportTicketStatus::Closed->value)
                ->update(['status' => SupportTicketStatus::Closed->value, 'respond_by' => null, 'closed_at' => now()]);
            DelayedChange::query()->where('account_id', $account->id)->delete();
            TransferAwayRequest::query()->where('account_id', $account->id)->delete();
            Domain::query()->where('account_id', $account->id)->whereNotNull('auth_code')->update(['auth_code' => null]);

            $account->forceFill([
                'name' => 'Closed account',
                'invitation_code' => null,
                'vat_id' => null,
                'einvoice_address' => null,
                'einvoice_operator' => null,
                'frozen_reason' => null,
                'anonymised_at' => now(),
            ])->save();

            Audit::record('account.anonymised', null, [], $account->id);
        });
    }

    /**
     * A holder: every detail goes, and it leaves the account's list of holders (soft-deleted). Orders and domains
     * that point to it keep pointing to what is left.
     */
    public function contact(Contact $contact): void
    {
        ContactRegistryHandle::query()->where('contact_id', $contact->id)->delete();

        $contact->forceFill([
            'first_name' => 'Deleted',
            'last_name' => null,
            'organization' => null,
            'registration_number' => null,
            'vat_number' => null,
            'email' => 'deleted-contact-'.$contact->id.'@anonymised.invalid',
            'phone' => '',
            'address_line1' => '',
            'address_line2' => null,
            'city' => '',
            'postal_code' => '',
            'state' => null,
            'registry_data' => null,
            'is_default' => false,
            'email_verified_at' => null,
            'details_confirmed_at' => null,
        ])->save();

        if (! $contact->trashed()) {
            $contact->delete();
        }
    }
}
