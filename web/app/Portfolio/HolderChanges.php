<?php

namespace App\Portfolio;

use App\ClientArea\ClientAreaProblem;
use App\ClientArea\DomainActions;
use App\ClientArea\HolderEmails;
use App\ClientArea\IdentityCheck;
use App\Enums\DelayedChangeKind;
use App\Enums\DomainContactRole;
use App\Enums\DomainStatus;
use App\Enums\HolderChangeStatus;
use App\Enums\RegistryBackend;
use App\Enums\RegistryOperationType;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\DomainMove;
use App\Models\HolderChange;
use App\Models\RegistryOperation;
use App\Models\User;
use App\Node\Sleeper;
use App\Notifications\HolderChangeNews;
use App\Privacy\Anonymiser;
use App\Privacy\HolderUse;
use App\Registry\Data\HolderChangeState;
use App\Registry\Pipeline\OperationQueue;
use App\Registry\Pipeline\OperationRequest;
use App\Registry\RegistryError;
use App\Security\ChangeDelay;
use App\Security\SecurityAlerts;
use App\Security\SecurityProblem;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use App\Whois\WhoisPrivacy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

/**
 * Giving a domain to another person or organisation (P66). The registry decides: until it has made the change, the domain
 * keeps the holder it has, here too. A correction of the same holder's details is App\ClientArea\HolderDetails.
 *
 * Traficom wants the present holder's consent when the business ID or the kind of holder changes: it emails them a key,
 * which neither we nor it shows to anybody else, and makes the change once the key comes back. The present holder can
 * enter it through a link of their own, or pass it on. The other registries have their own ways: Dynadot asks by email
 * if it wants to know, OVH's and .ax's are done by hand.
 *
 * It starts in three places: an owner asks for it on the domain's page, the receiver of a move names a holder of their own
 * (DomainMoves), and a .fi domain arrives from another registrar, whose record of the holder is still the registry's.
 */
class HolderChanges
{
    /** Why a change stopped or waits again; worded by HolderTexts. */
    public const KEY_REFUSED = 'key_refused';

    public const KEY_RAN_OUT = 'key_ran_out';

    public const REFUSED = 'refused';

    public function __construct(
        private readonly OperationQueue $operations,
        private readonly IdentityCheck $identity,
        private readonly ChangeDelay $delay,
        private readonly SecurityAlerts $alerts,
        private readonly HolderEmails $emails,
        private readonly Anonymiser $anonymiser,
        private readonly Sleeper $sleeper,
    ) {}

    public static function open(Domain $domain): ?HolderChange
    {
        return HolderChange::query()
            ->where('domain_id', $domain->id)
            ->whereIn('status', array_map(fn (HolderChangeStatus $status): string => $status->value, HolderChangeStatus::OPEN))
            ->latest('id')
            ->first();
    }

    /**
     * Why the domain can't get another holder now; null when it can.
     */
    public function obstacle(Domain $domain): ?string
    {
        return $this->standsInTheWay($domain)
            ?? (self::open($domain) === null ? null : __('A new holder for :domain is on the way already.', ['domain' => LocaleFormat::domain($domain->name)]));
    }

    /**
     * An owner gives the domain to somebody else, having typed their password again.
     *
     * @throws ClientAreaProblem
     * @throws SecurityProblem
     */
    public function ask(Domain $domain, User $user, Contact $holder, string $password, ?string $code): HolderChange
    {
        $account = $domain->account()->firstOrFail();
        $this->guardOwner($domain, $user);
        $obstacle = $this->obstacle($domain);

        if ($obstacle !== null) {
            throw new ClientAreaProblem($obstacle);
        }

        if ($holder->account_id !== $account->id) {
            throw new ClientAreaProblem(__('Choose one of your own contacts as the holder.'));
        }

        if (self::present($domain)?->id === $holder->id && ! $this->isUnfinished($domain, $holder)) {
            throw new ClientAreaProblem(__('That is the holder :domain has.', ['domain' => LocaleFormat::domain($domain->name)]));
        }

        // Each one may send the present holder an email, from us and from the registry.
        if (HolderChange::query()->where('domain_id', $domain->id)->where('created_at', '>', now()->subDay())->count() >= config()->integer('northname.portfolio.holder_changes_a_day')) {
            throw new ClientAreaProblem(__('That is as much as we do in a day. Go on tomorrow, or write to us.'));
        }

        $this->identity->verify($user, $password, $code);

        return DB::transaction(function () use ($domain, $account, $user, $holder): HolderChange {
            if (! $this->delay->applies($account)) {
                return $this->begin($domain, $holder, $user);
            }

            $change = $this->record($domain, $holder, $user, HolderChangeStatus::Held);
            $this->delay->hold($account, $domain, $user, DelayedChangeKind::Holder, ['holder_change' => $change->uuid]);

            return $change;
        });
    }

    /**
     * Off to the registry, without asking anybody again.
     */
    public function begin(Domain $domain, Contact $holder, ?User $by, ?DomainMove $move = null): HolderChange
    {
        $change = $this->record($domain, $holder, $by, HolderChangeStatus::Asked, $move);
        $this->send($change);

        return $change;
    }

    /**
     * A domain has come from another registrar, whose record of the holder the registry still has. The holder our customer
     * named may be the same, and then ours takes its place without a key.
     */
    public function afterTransfer(Domain $domain): void
    {
        $holder = self::present($domain);

        if ($holder !== null && self::open($domain) === null) {
            $this->begin($domain, $holder, null);
        }
    }

    /**
     * The key the registry emailed to the present holder, from them (no user: through their own link) or from an owner they
     * passed it to.
     *
     * @throws ClientAreaProblem
     */
    public function giveKey(HolderChange $change, string $key, ?User $by): void
    {
        $domain = $change->domain()->firstOrFail();

        if ($by !== null) {
            $this->guardOwner($domain, $by);
        }

        $key = trim($key);

        if ($key === '' || mb_strlen($key) > 100 || preg_match('/\s/u', $key) === 1) {
            throw new ClientAreaProblem(__('Paste the key exactly as it stands in the registry’s email.'));
        }

        $this->again($change, $domain, $key);
        Audit::record('domain.holder_key_given', $by, ['domain' => $domain->name, 'change' => $change->uuid, 'by_holder' => $by === null], $change->getAttribute('account_id'));
    }

    /**
     * Waits a moment for what the registry says to a key, so that whoever typed it hears at once if it is wrong: the present
     * holder has no other way to learn it. Without an answer by then the change is on its way all the same.
     */
    public function awaitAnswer(HolderChange $change): HolderChange
    {
        $turns = 2 * config()->integer('northname.portfolio.holder_answer_seconds');

        while ($change->refresh()->status === HolderChangeStatus::Asked && $turns-- > 0) {
            $this->sleeper->sleep(500);
        }

        return $change;
    }

    /**
     * The registry sends the present holder another key, which makes the earlier one useless.
     *
     * @throws ClientAreaProblem
     */
    public function askForAnotherKey(HolderChange $change, User $user): void
    {
        $domain = $change->domain()->firstOrFail();
        $this->guardOwner($domain, $user);
        $this->again($change, $domain, null);
        Audit::record('domain.holder_key_asked', $user, ['domain' => $domain->name, 'change' => $change->uuid], $change->getAttribute('account_id'));
    }

    /**
     * The holder stays. Only while it waits for somebody: what the registry works on can't be called back.
     *
     * @throws ClientAreaProblem
     */
    public function cancel(HolderChange $change, User $user): void
    {
        $domain = $change->domain()->firstOrFail();
        $this->guardOwner($domain, $user);

        $cancelled = HolderChange::query()->whereKey($change->id)->where('status', HolderChangeStatus::NeedsKey->value)
            ->update(['status' => HolderChangeStatus::Cancelled->value, 'holder_key' => null, 'ended_at' => now()]);

        if ($cancelled === 0) {
            throw new ClientAreaProblem(__('This change can’t be cancelled any more.'));
        }

        Audit::record('domain.holder_change_cancelled', $user, ['domain' => $domain->name, 'change' => $change->uuid], $change->getAttribute('account_id'));
    }

    /**
     * What the registry said, or a person who made the change there by hand.
     */
    public function answered(RegistryOperation $operation, HolderChangeState $state): void
    {
        $change = $this->of($operation);

        if ($change === null || ! $change->status->isOpen()) {
            return;
        }

        if ($state === HolderChangeState::KeySent) {
            $change->update(['status' => HolderChangeStatus::NeedsKey, 'key_sent_at' => now(), 'holder_key' => null]);
            Audit::record('domain.holder_key_sent', null, ['domain' => $change->domain?->name, 'change' => $change->uuid], $change->getAttribute('account_id'));
            $this->tellAboutKey($change);

            return;
        }

        $this->apply($change);
    }

    /**
     * It couldn't be done. With a wrong key it waits for the right one; anything else ends it, and the holder stays.
     */
    public function refused(RegistryOperation $operation, string $code): void
    {
        $change = $this->of($operation);

        if ($change === null || ! $change->status->isOpen()) {
            return;
        }

        if ($code === RegistryError::HOLDER_KEY_INVALID) {
            $change->update(['status' => HolderChangeStatus::NeedsKey, 'holder_key' => null, 'problem' => self::KEY_REFUSED]);

            return;
        }

        $this->end($change, HolderChangeStatus::Failed, self::REFUSED);
    }

    /**
     * Changes whose key nobody has passed on while it worked (`portfolio:close`).
     */
    public function closeOld(): int
    {
        $old = HolderChange::query()
            ->where('status', HolderChangeStatus::NeedsKey->value)
            ->where('key_sent_at', '<', now()->subDays(config()->integer('northname.portfolio.holder_key_days')))
            ->get();

        foreach ($old as $change) {
            $this->end($change, HolderChangeStatus::Cancelled, self::KEY_RAN_OUT);
        }

        return $old->count();
    }

    /**
     * The owners' waiting time is over, or they have all said yes (App\Security\ChangeDelay).
     *
     * @throws SecurityProblem
     */
    public function release(string $uuid): void
    {
        $change = HolderChange::query()->where('uuid', $uuid)->where('status', HolderChangeStatus::Held->value)->first();

        if ($change === null) {
            throw new SecurityProblem(__('This change is no longer waiting.'));
        }

        $obstacle = $this->standsInTheWay($change->domain()->firstOrFail());

        if ($obstacle !== null) {
            $change->update(['status' => HolderChangeStatus::Failed, 'ended_at' => now(), 'problem' => self::REFUSED]);

            throw new SecurityProblem($obstacle);
        }

        $this->send($change);
    }

    /**
     * The owners cancelled it while it waited for them.
     */
    public function drop(string $uuid): void
    {
        HolderChange::query()->where('uuid', $uuid)->where('status', HolderChangeStatus::Held->value)
            ->update(['status' => HolderChangeStatus::Cancelled->value, 'ended_at' => now()]);
    }

    /**
     * The present holder's own page, where they can enter the key. Signed: the email it came with is the proof.
     */
    public static function link(HolderChange $change, Contact $present): string
    {
        return URL::temporarySignedRoute('holder-key.show', now()->addDays(config()->integer('northname.portfolio.holder_key_days')), [
            'holderChange' => $change->uuid,
            'holder' => self::fingerprint($present),
        ]);
    }

    /**
     * The changes this present holder has a key for: this one, and those of the same move.
     *
     * @return list<HolderChange>
     */
    public static function waitingFor(HolderChange $change, string $holder): array
    {
        $query = HolderChange::query()->where('status', HolderChangeStatus::NeedsKey->value)->with(['domain', 'contact']);
        $move = $change->getAttribute('domain_move_id');
        $move === null ? $query->whereKey($change->id) : $query->where('domain_move_id', $move);

        return array_values($query->orderBy('id')->get()->filter(function (HolderChange $other) use ($holder): bool {
            $present = $other->domain === null ? null : self::present($other->domain);

            return $present !== null && $present->id !== $other->getAttribute('contact_id') && hash_equals(self::fingerprint($present), $holder);
        })->all());
    }

    /**
     * The holder the domain has now, as we know it.
     */
    public static function present(Domain $domain): ?Contact
    {
        return $domain->contacts()->withTrashed()->wherePivot('role', DomainContactRole::Registrant->value)->first();
    }

    /**
     * We have this holder on record, but the registry was never brought to agree: a domain that came from another registrar,
     * whose key nobody passed on.
     */
    private function isUnfinished(Domain $domain, Contact $holder): bool
    {
        $last = HolderChange::query()->where('domain_id', $domain->id)->latest('id')->first();

        return $last !== null
            && (int) $last->getAttribute('contact_id') === $holder->id
            && in_array($last->status, [HolderChangeStatus::Cancelled, HolderChangeStatus::Failed], true);
    }

    private static function fingerprint(Contact $contact): string
    {
        return sha1(mb_strtolower(trim($contact->email)));
    }

    private function record(Domain $domain, Contact $holder, ?User $by, HolderChangeStatus $status, ?DomainMove $move = null): HolderChange
    {
        $change = HolderChange::create([
            'domain_id' => $domain->id,
            'account_id' => $domain->account_id,
            'contact_id' => $holder->id,
            'requested_by' => $by?->id,
            'domain_move_id' => $move?->id,
            'status' => $status,
        ]);

        Audit::record('domain.holder_change_requested', $by, [
            'domain' => $domain->name,
            'change' => $change->uuid,
            'contact' => $holder->id,
        ], $domain->account_id);

        return $change;
    }

    private function send(HolderChange $change): void
    {
        $domain = $change->domain()->firstOrFail();
        $change->update(['status' => HolderChangeStatus::Asked, 'problem' => null]);
        $this->operations->queue($domain->tld()->firstOrFail()->backend, RegistryOperationType::ChangeHolder, ['change' => $change->uuid], $domain);
    }

    /**
     * @throws ClientAreaProblem
     */
    private function again(HolderChange $change, Domain $domain, ?string $key): void
    {
        $obstacle = $this->standsInTheWay($domain);

        if ($obstacle !== null) {
            throw new ClientAreaProblem($obstacle);
        }

        DB::transaction(function () use ($change, $key): void {
            $locked = HolderChange::query()->lockForUpdate()->findOrFail($change->id);

            if ($locked->status !== HolderChangeStatus::NeedsKey) {
                throw new ClientAreaProblem(__('This change isn’t waiting for a key.'));
            }

            $locked->update(['holder_key' => $key]);
            $this->send($locked);
        });
    }

    /**
     * The registry has the new holder, so we have them too.
     */
    private function apply(HolderChange $change): void
    {
        $domain = $change->domain()->firstOrFail();
        $holder = $change->contact()->firstOrFail();
        $before = $domain->contacts()->withTrashed()->get()->unique('id');
        $sameAsBefore = self::present($domain)?->id === $holder->id;

        // The registrar has hidden a person before it heard their name (OperationExecutor, P67).
        if (WhoisPrivacy::hidesFirst($domain, $holder)) {
            $domain->update(['whois_privacy' => true]);
        }

        $domain->contacts()->detach();

        foreach (DomainContactRole::cases() as $role) {
            $domain->contacts()->attach($holder->id, ['role' => $role->value]);
        }

        $change->update(['status' => HolderChangeStatus::Done, 'holder_key' => null, 'problem' => null, 'ended_at' => now()]);
        $requester = $change->requestedBy()->first();

        Audit::record('domain.holder_changed', $requester, [
            'domain' => $domain->name,
            'change' => $change->uuid,
            'contact' => $holder->id,
        ], $change->getAttribute('account_id'));

        // Somebody else's details, which this account had only as long as the domain was theirs.
        foreach ($before as $contact) {
            if ($contact->id !== $holder->id && $contact->came_with_domain && ! HolderUse::inUse($contact)) {
                $this->anonymiser->contact($contact);
            }
        }

        // The receiver of a move named the holder a moment ago, and the giver has heard of the move.
        if (! $sameAsBefore && $change->getAttribute('domain_move_id') === null) {
            $this->alerts->registrantChanged($domain, 'northname');
        }

        $customer = $requester ?? $change->account()->first()?->firstOwner();

        // A .fi or .ax holder's email must be shown to work (M68 § 3.4, P53).
        if ($customer !== null && in_array($domain->tld()->firstOrFail()->backend, [RegistryBackend::FiEpp, RegistryBackend::AxManual], true)) {
            $this->emails->check($holder, $customer);
        }
    }

    private function end(HolderChange $change, HolderChangeStatus $status, string $problem): void
    {
        $change->update(['status' => $status, 'problem' => $problem, 'holder_key' => null, 'ended_at' => now()]);
        Audit::record('domain.holder_change_ended', null, ['domain' => $change->domain?->name, 'change' => $change->uuid, 'why' => $problem], $change->getAttribute('account_id'));
        $owners = $this->delay->owners($change->account()->firstOrFail());
        DB::afterCommit(fn () => Notification::send($owners, new HolderChangeNews(HolderChangeNews::ENDED, $change)));
    }

    /**
     * The registry's email means little to somebody who doesn't know what it is about, so the present holder hears it from
     * us too, with their own link; and the owners, who wait for the key. Once for all the domains of a move.
     */
    private function tellAboutKey(HolderChange $change): void
    {
        $move = $change->move()->first();

        if ($move !== null && DomainMove::query()->whereKey($move->id)->whereNull('keys_told_at')->update(['keys_told_at' => now()]) === 0) {
            return;
        }

        $owners = $this->delay->owners($change->account()->firstOrFail());
        $present = $change->domain === null ? null : self::present($change->domain);
        // After a transfer in, only the registry knows whom it has on record.
        $present = $present?->id === $change->getAttribute('contact_id') ? null : $present;
        $locale = ($move?->fromAccount()->first()?->firstOwner() ?? $owners->first())?->preferredLocale() ?? config()->string('app.locale');

        DB::afterCommit(function () use ($change, $owners, $present, $locale): void {
            Notification::send($owners, new HolderChangeNews(HolderChangeNews::KEY_SENT, $change));

            if ($present !== null) {
                Notification::route('mail', $present->email)->notify((new HolderChangeNews(HolderChangeNews::KEY_FOR_YOU, $change, self::link($change, $present)))->locale($locale));
            }
        });
    }

    private function of(RegistryOperation $operation): ?HolderChange
    {
        try {
            return OperationRequest::of($operation)->holderChange();
        } catch (RegistryError) {
            return null;
        }
    }

    /**
     * What forbids another holder, apart from a change that is on the way already.
     */
    private function standsInTheWay(Domain $domain): ?string
    {
        return match (true) {
            $domain->isSuspended() => DomainActions::suspendedMessage($domain),
            $domain->account()->firstOrFail()->isFrozen() => __('This account is frozen, so its domains stay as they are. Contact us to sort it out.'),
            $domain->status !== DomainStatus::Active => __(':domain can’t be changed while it is not active.', ['domain' => LocaleFormat::domain($domain->name)]),
            default => null,
        };
    }

    /**
     * @throws ClientAreaProblem
     */
    private function guardOwner(Domain $domain, User $user): void
    {
        if ($user->roleIn($domain->account()->firstOrFail())?->managesTeam() !== true) {
            throw new ClientAreaProblem(__('Only the account’s owners can do this.'));
        }
    }
}
