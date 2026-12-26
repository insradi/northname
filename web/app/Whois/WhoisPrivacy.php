<?php

namespace App\Whois;

use App\ClientArea\ClientAreaProblem;
use App\ClientArea\DomainActions;
use App\Enums\ContactType;
use App\Enums\DomainStatus;
use App\Enums\RegistryOperationType;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\OrderItem;
use App\Models\RegistryOperation;
use App\Models\Tld;
use App\Models\User;
use App\Notifications\HolderMadePublic;
use App\Portfolio\HolderChanges;
use App\Registry\Pipeline\OperationQueue;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Whether the public record (WHOIS and RDAP) shows who holds a domain (P67).
 *
 * Dynadot keeps the holder out of it, free of charge, for the endings that allow it (`tlds.supports_privacy`, from its price
 * list). A new domain starts as its order says (`orders.whois_privacy`), and there a person is hidden and an organisation
 * isn't, until the customer decides. The other registries have rules of their own and nothing to switch (PrivacyTexts).
 *
 * `domains.whois_privacy` is what the registrar has confirmed: true when the holder is hidden, false when everyone can see
 * them, null when nobody has said. Customers switch it through App\ClientArea\DomainActions.
 */
class WhoisPrivacy
{
    public function __construct(private readonly OperationQueue $operations) {}

    /**
     * Whether there is a switch for this ending.
     */
    public static function offered(?Tld $tld): bool
    {
        return $tld?->supports_privacy === true;
    }

    /**
     * Whether any ending sold here has one. A shop without them doesn't speak of it.
     */
    public static function anywhere(): bool
    {
        return Tld::query()->where('is_active', true)->where('supports_privacy', true)->exists();
    }

    /**
     * What it is until the customer decides.
     */
    public static function byDefault(ContactType $type): bool
    {
        return $type === ContactType::Person;
    }

    /**
     * Being given a domain doesn't make anybody public: a new holder who is a person is hidden before the registrar hears
     * who they are (OperationExecutor).
     */
    public static function hidesFirst(Domain $domain, Contact $next): bool
    {
        return $next->type === ContactType::Person && $domain->whois_privacy !== true && self::offered($domain->tld()->first());
    }

    /**
     * A domain has just been registered, or has come from another registrar.
     */
    public function settle(Domain $domain, ?OrderItem $item): void
    {
        $holder = HolderChanges::present($domain);

        if ($holder !== null && self::offered($domain->tld()->first())) {
            $this->queue($domain, $item?->order()->first()->whois_privacy ?? self::byDefault($holder->type));
        }
    }

    /**
     * The registrar has done it.
     */
    public function applied(Domain $domain, bool $hidden): void
    {
        $wasPublic = $domain->whois_privacy === false;
        $domain->update(['whois_privacy' => $hidden]);

        if (! $hidden && ! $wasPublic) {
            $this->tellHolder($domain);
        }
    }

    /**
     * The registrar hasn't. Where we didn't know before either, it is asked how things are, so that the domain's page
     * doesn't guess.
     */
    public function refused(Domain $domain): void
    {
        if ($domain->whois_privacy === null) {
            $this->operations->queue($domain->tld()->firstOrFail()->backend, RegistryOperationType::Sync, ['domain' => $domain->name], $domain);
        }
    }

    /**
     * Staff hide a holder who asks for it. One who isn't in the account has no other way, and may take their yes back at any
     * time (GDPR art. 7). Staff never make anybody public.
     *
     * @throws ClientAreaProblem
     */
    public function hideByStaff(Domain $domain, User $staff, string $reason): RegistryOperation
    {
        $name = LocaleFormat::domain($domain->name);
        $problem = match (true) {
            ! self::offered($domain->tld()->first()) => PrivacyTexts::noSwitch($domain->tld()->firstOrFail()),
            $domain->status !== DomainStatus::Active => __(':domain can’t be changed while it is not active.', ['domain' => $name]),
            $domain->whois_privacy === true => __('The holder’s details are hidden already.'),
            app(DomainActions::class)->pending($domain, [RegistryOperationType::SetPrivacy]) => __('A change like this is already on its way to the registry. Wait until it is done.'),
            default => null,
        };

        if ($problem !== null) {
            throw new ClientAreaProblem($problem);
        }

        Audit::record('domain.privacy_requested', $staff, ['domain' => $domain->name, 'hidden' => true, 'reason' => mb_substr($reason, 0, 500)], $domain->account_id);

        return $this->queue($domain, true);
    }

    private function queue(Domain $domain, bool $hidden): RegistryOperation
    {
        return $this->operations->queue($domain->tld()->firstOrFail()->backend, RegistryOperationType::SetPrivacy, ['hidden' => $hidden], $domain);
    }

    /**
     * A person who isn't in the account has agreed to it only by the customer's word, so they hear of it from us.
     */
    private function tellHolder(Domain $domain): void
    {
        $holder = HolderChanges::present($domain);
        $account = $domain->account()->first();

        if ($holder === null || $account === null || $holder->type !== ContactType::Person) {
            return;
        }

        $email = mb_strtolower(trim($holder->email));
        $members = $account->users()->pluck('email')->map(fn (mixed $member): string => mb_strtolower((string) $member))->all();

        if ($email === '' || in_array($email, $members, true)) {
            return;
        }

        $notice = (new HolderMadePublic($domain->name))->locale($account->firstOwner()?->preferredLocale() ?? config()->string('app.locale'));
        DB::afterCommit(fn () => Notification::route('mail', $email)->notify($notice));
    }
}
