<?php

namespace App\ClientArea;

use App\Enums\AccountRole;
use App\Enums\DomainStatus;
use App\Models\Account;
use App\Models\Contact;
use App\Models\DataConfirmation;
use App\Models\Domain;
use App\Models\User;
use App\Notifications\ConfirmYourDetails;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

/**
 * Once a year each account is shown the holder details the registries have and asked to confirm or correct them
 * (P53): ICANN's Whois Data Reminder Policy for gTLDs, and the accuracy the law asks for .fi and .ax (Act 917/2014
 * § 170, M68 § 3.4). Owners get every holder of the account; a holder who isn't a member gets only their own details.
 * What each request showed is kept (`data_confirmations`), for audits.
 */
class HolderDataReminders
{
    /** How long the link in the email works. */
    public const LINK_DAYS = 60;

    public function __construct(private readonly HolderDetails $details) {}

    /**
     * Accounts with live domains whose last request, or their first registration, is a year old or more. A domain that came
     * from another registrar (P66) counts from the day it came: its holder's details were entered then.
     *
     * @return Collection<int, Account>
     */
    public function due(?CarbonInterface $now = null, int $limit = 200): Collection
    {
        $yearAgo = CarbonImmutable::instance($now ?? now())->subYear();

        return Account::query()
            ->whereHas('domains', fn ($query) => $query
                ->whereIn('status', [DomainStatus::Active->value, DomainStatus::Expired->value, DomainStatus::Redemption->value])
                ->where('registered_at', '<=', $yearAgo)
                ->where('created_at', '<=', $yearAgo))
            ->whereDoesntHave('dataConfirmations', fn ($query) => $query->where('sent_at', '>', $yearAgo))
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    public function send(Account $account): ?DataConfirmation
    {
        $holders = $this->details->holders($account);

        if ($holders->isEmpty()) {
            return null;
        }

        $shown = $holders->map(fn (array $row): array => self::describe($row['contact'], $row['domains']))->values()->all();
        $request = DataConfirmation::create([
            'account_id' => $account->id,
            'sent_at' => now(),
            'contact_ids' => $holders->map(fn (array $row): int => $row['contact']->id)->values()->all(),
            'shown' => $shown,
        ]);

        $owners = $account->users()->wherePivot('role', AccountRole::Owner->value)->orderBy('users.id')->get();
        $ownerEmails = $owners->map(fn (User $owner): string => mb_strtolower((string) $owner->email))->all();
        $locale = $owners->first()?->preferredLocale() ?? config()->string('app.locale');
        $sent = $owners->count();

        if ($owners->isNotEmpty()) {
            Notification::send($owners, new ConfirmYourDetails($shown, $this->link($request), forOwners: true));
        }

        // A holder who isn't an owner sees only their own details.
        foreach ($holders as $index => $row) {
            $email = mb_strtolower(trim($row['contact']->email));

            if ($email !== '' && ! in_array($email, $ownerEmails, true)) {
                Notification::route('mail', $email)
                    ->notify((new ConfirmYourDetails([$shown[$index]], $this->link($request, $row['contact']), forOwners: false))->locale($locale));
                $sent++;
            }
        }

        $request->update(['recipients' => $sent]);
        Audit::record('contact.details_reminder_sent', null, ['request' => $request->uuid, 'recipients' => $sent], $account->id);

        return $request;
    }

    /**
     * The personal link: the whole account for owners, one holder for a holder.
     */
    public function link(DataConfirmation $request, ?Contact $holder = null): string
    {
        return URL::temporarySignedRoute('details.show', now()->addDays(self::LINK_DAYS), array_filter([
            'confirmation' => $request->uuid,
            'holder' => $holder?->id,
        ]));
    }

    /**
     * What a holder's registry record says, as shown to them: never the identity code or date of birth.
     *
     * @param  list<Domain>  $domains
     * @return array{name: string, organization: ?string, email: string, phone: string, address: list<string>, country: string, domains: list<string>}
     */
    public static function describe(Contact $contact, array $domains): array
    {
        return [
            'name' => trim($contact->first_name.' '.$contact->last_name),
            'organization' => $contact->organization,
            'email' => $contact->email,
            'phone' => $contact->phone,
            'address' => array_values(array_filter([
                $contact->address_line1,
                $contact->address_line2,
                trim($contact->postal_code.' '.$contact->city),
                $contact->state,
            ], fn (?string $line): bool => $line !== null && $line !== '')),
            'country' => $contact->country_code,
            'domains' => array_map(fn (Domain $domain): string => $domain->name, $domains),
        ];
    }
}
