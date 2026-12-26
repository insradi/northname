<?php

namespace App\Portfolio;

use App\Checkout\Agreements;
use App\ClientArea\ClientAreaProblem;
use App\ClientArea\DomainActions;
use App\ClientArea\IdentityCheck;
use App\Enums\AccountRole;
use App\Enums\DelayedChangeKind;
use App\Enums\DomainMoveStatus;
use App\Enums\DomainStatus;
use App\Enums\RegistryBackend;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Enums\TransferAwayStatus;
use App\Models\Account;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\DomainMove;
use App\Models\DomainMoveItem;
use App\Models\User;
use App\Notifications\DomainMoveNews;
use App\Notifications\DomainsOffered;
use App\Notifications\HolderOfMovedDomains;
use App\Security\ChangeDelay;
use App\Security\SecurityAlerts;
use App\Security\SecurityProblem;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Moving domains to another account here (P66). An owner offers them to somebody by email address; whoever signs in with
 * that address takes them into an account they own, or says no. No registry is asked: the registrar stays the same, and so
 * does the holder, unless the receiver names one of their own (HolderChanges).
 *
 * It is as final as a transfer to another registrar, so it is guarded like one: the giver types their password again, the
 * account's change delay holds it (P49), its owners and technical members hear of it with time to stop it, and a domain that
 * is suspended, in a frozen account or in the middle of something can't go.
 *
 * All or nothing: whoever has been promised three domains gets three, or none.
 */
class DomainMoves
{
    /** Work at the registry that only looks. */
    private const HARMLESS = [
        RegistryOperationType::Check, RegistryOperationType::Info, RegistryOperationType::Sync,
        RegistryOperationType::TransferStatus, RegistryOperationType::TransferAwayStatus,
    ];

    public function __construct(
        private readonly IdentityCheck $identity,
        private readonly ChangeDelay $delay,
        private readonly SecurityAlerts $alerts,
        private readonly Handover $handover,
        private readonly HolderChanges $holders,
        private readonly Agreements $agreements,
    ) {}

    /**
     * Why the domain can't go to another account now; null when it can.
     */
    public function obstacle(Domain $domain, ?DomainMove $move = null): ?string
    {
        $name = ['domain' => LocaleFormat::domain($domain->name)];

        return match (true) {
            $domain->isSuspended() => DomainActions::suspendedMessage($domain),
            $domain->status !== DomainStatus::Active => __(':domain isn’t active, so it can’t be moved. Renew it first if it has expired.', $name),
            self::openFor($domain, $move) => __(':domain is already on its way to another account.', $name),
            HolderChanges::open($domain) !== null => __(':domain is getting a new holder. Wait until that is done, or cancel it.', $name),
            $domain->transferAwayRequests()->whereIn('status', [TransferAwayStatus::Pending->value, TransferAwayStatus::Denying->value])->exists() => __('Somebody asked to move :domain to another registrar. Deny that first, on the domain’s page.', $name),
            $this->isBusy($domain) => __('A change to :domain is on its way to the registry. Try again when it is done.', $name),
            default => null,
        };
    }

    /**
     * An owner offers domains of the account to whoever reads mail at $email.
     *
     * @param  list<Domain>  $domains
     * @param  bool  $withMail  Their forwarded addresses go along
     *
     * @throws ClientAreaProblem
     * @throws SecurityProblem
     */
    public function start(Account $from, User $by, array $domains, string $email, bool $withMail, string $password, ?string $code): DomainMove
    {
        if ($by->roleIn($from)?->managesTeam() !== true) {
            throw new ClientAreaProblem(__('Only the account’s owners can do this.'));
        }

        if ($from->isFrozen()) {
            throw new ClientAreaProblem(__('This account is frozen, so its domains stay as they are. Contact us to sort it out.'));
        }

        $email = Str::lower(trim($email));

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new ClientAreaProblem(__('Enter a valid email address.'));
        }

        if ($domains === []) {
            throw new ClientAreaProblem(__('Choose at least one domain.'));
        }

        foreach ($domains as $domain) {
            $obstacle = $domain->account_id === $from->id ? $this->obstacle($domain) : __('The domain is no longer in this account.');

            if ($obstacle !== null) {
                throw new ClientAreaProblem($obstacle);
            }
        }

        $this->guardNumber($from, $email);
        $this->identity->verify($by, $password, $code);

        return DB::transaction(function () use ($from, $by, $domains, $email, $withMail): DomainMove {
            $held = $this->delay->applies($from);
            $move = DomainMove::create([
                'from_account_id' => $from->id,
                'started_by' => $by->id,
                'to_email' => $email,
                'with_mail' => $withMail,
                'status' => $held ? DomainMoveStatus::Held : DomainMoveStatus::Offered,
            ]);

            foreach ($domains as $domain) {
                $move->items()->create(['domain_id' => $domain->id, 'domain_name' => $domain->name]);
            }

            Audit::record('domains.move_started', $by, ['move' => $move->uuid, 'to' => $email, 'domains' => self::names($move)], $from->id);

            if ($held) {
                $this->delay->hold($from, null, $by, DelayedChangeKind::MoveDomains, ['move' => $move->uuid]);
            } else {
                $this->offer($move);
            }

            return $move;
        });
    }

    /**
     * Whether this person is the one the domains were offered to.
     */
    public static function isFor(DomainMove $move, User $user): bool
    {
        return ! $user->is_staff
            && $user->hasVerifiedEmail()
            && is_string($move->to_email)
            && Str::lower((string) $user->email) === $move->to_email;
    }

    /**
     * What the receiver accepts: our terms and those of the registries, as for an order, except for what only an order has.
     *
     * @return array<string, array{label: string, url: string, version: string, sentence: HtmlString}>
     */
    public function agreements(DomainMove $move): array
    {
        return array_diff_key($this->agreements->for(self::backends($move)), [Agreements::START_NOW => true]);
    }

    /**
     * @return list<RegistryBackend>
     */
    public static function backends(DomainMove $move): array
    {
        $backends = [];

        foreach (self::domains($move) as $domain) {
            $backend = $domain->tld()->first()?->backend;

            if ($backend !== null && ! in_array($backend, $backends, true)) {
                $backends[] = $backend;
            }
        }

        return $backends;
    }

    /**
     * The receiver takes the domains into an account of theirs.
     *
     * @param  ?Contact  $holder  A new holder, one of that account's contacts; null keeps the one there is
     * @param  list<string>  $accepted  Keys of the agreements they ticked
     *
     * @throws ClientAreaProblem
     */
    public function accept(DomainMove $move, User $by, Account $to, ?Contact $holder, array $accepted): void
    {
        $this->guardAnswer($move, $by);

        if ($by->roleIn($to) !== AccountRole::Owner) {
            throw new ClientAreaProblem(__('Choose an account that you own.'));
        }

        if ($to->isFrozen()) {
            throw new ClientAreaProblem(__('That account is frozen, so it can’t take domains. Contact us to sort it out.'));
        }

        if ($to->id === (int) $move->getAttribute('from_account_id')) {
            throw new ClientAreaProblem(__('The domains are in that account already. Choose another one.'));
        }

        if ($holder !== null && $holder->account_id !== $to->id) {
            throw new ClientAreaProblem(__('Choose one of your own contacts as the holder.'));
        }

        $required = $this->agreements($move);
        $missing = array_diff(array_keys($required), $accepted);

        if ($missing !== []) {
            throw new ClientAreaProblem(__('Please accept :terms.', ['terms' => implode(', ', array_map(fn (string $key): string => $required[$key]['label'], $missing))]));
        }

        DB::transaction(function () use ($move, $by, $to, $holder, $required): void {
            $locked = DomainMove::query()->lockForUpdate()->findOrFail($move->id);
            $this->guardAnswer($locked, $by);
            $from = $locked->fromAccount()->firstOrFail();

            if ($from->isFrozen()) {
                throw new ClientAreaProblem(__('These domains can’t move right now. Ask the person who offered them to contact us.'));
            }

            $domains = $this->ready($locked, $from);
            $this->tellHolders($domains, $from, $to, $holder !== null);
            $this->handover->make($domains, $to, $by, $locked->with_mail);

            $locked->update([
                'status' => DomainMoveStatus::Accepted,
                'to_account_id' => $to->id,
                'answered_by' => $by->id,
                'new_holder' => $holder !== null,
                'agreements' => array_map(fn (array $agreement): string => $agreement['version'], $required),
                'ended_at' => now(),
            ]);

            $names = self::names($locked);
            Audit::record('domains.moved_out', $by, ['move' => $locked->uuid, 'domains' => $names], $from->id);
            Audit::record('domains.moved_in', $by, ['move' => $locked->uuid, 'domains' => $names, 'new_holder' => $holder !== null], $to->id);

            foreach ($holder === null ? [] : $domains as $domain) {
                $this->holders->begin($domain, $holder, $by, $locked);
            }

            $this->tellGivers($locked, DomainMoveNews::ACCEPTED);
        });

        $move->refresh();
    }

    /**
     * @throws ClientAreaProblem
     */
    public function decline(DomainMove $move, User $by): void
    {
        $this->guardAnswer($move, $by);
        $this->end($move, DomainMoveStatus::Declined, $by, 'domains.move_declined');
        $this->tellGivers($move, DomainMoveNews::DECLINED);
    }

    /**
     * An owner of the giving account, or whoever started it, calls it off.
     *
     * @throws ClientAreaProblem
     */
    public function cancel(DomainMove $move, User $by): void
    {
        $from = $move->fromAccount()->firstOrFail();
        $role = $by->roleIn($from);

        if ($role === null || ($role !== AccountRole::Owner && (int) $move->getAttribute('started_by') !== $by->id)) {
            throw new ClientAreaProblem(__('Only the account’s owners can do this.'));
        }

        if ($move->status !== DomainMoveStatus::Offered) {
            throw new ClientAreaProblem(__('This offer is over, so it can’t be called off.'));
        }

        $this->end($move, DomainMoveStatus::Cancelled, $by, 'domains.move_cancelled');
        $this->tellGivers($move, DomainMoveNews::CANCELLED);
    }

    /**
     * Offers nobody answered in time (`portfolio:close`).
     */
    public function closeOld(): int
    {
        $old = DomainMove::query()->where('status', DomainMoveStatus::Offered->value)->where('expires_at', '<=', now())->get();

        foreach ($old as $move) {
            $this->end($move, DomainMoveStatus::Expired, null, 'domains.move_expired');
            $this->tellGivers($move, DomainMoveNews::EXPIRED);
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
        $move = DomainMove::query()->where('uuid', $uuid)->where('status', DomainMoveStatus::Held->value)->first();

        if ($move === null) {
            throw new SecurityProblem(__('This change is no longer waiting.'));
        }

        foreach ($move->items()->with('domain')->get() as $item) {
            $obstacle = $this->obstacleTo($item, $move);

            if ($obstacle !== null) {
                $move->update(['status' => DomainMoveStatus::Cancelled, 'ended_at' => now()]);

                throw new SecurityProblem($obstacle);
            }
        }

        $this->offer($move);
    }

    /**
     * The owners cancelled it while it waited for them.
     */
    public function drop(string $uuid): void
    {
        DomainMove::query()->where('uuid', $uuid)->where('status', DomainMoveStatus::Held->value)
            ->update(['status' => DomainMoveStatus::Cancelled->value, 'ended_at' => now()]);
    }

    /**
     * Open offers to this person, for the first page they see.
     *
     * @return Builder<DomainMove>
     */
    public static function offeredTo(User $user): Builder
    {
        return DomainMove::query()
            ->where('status', DomainMoveStatus::Offered->value)
            ->where('expires_at', '>', now())
            ->when($user->hasVerifiedEmail(), fn (Builder $query): Builder => $query->where('to_email', Str::lower((string) $user->email)), fn (Builder $query): Builder => $query->whereRaw('1 = 0'));
    }

    /**
     * @return list<string> Names as people read them
     */
    public static function names(DomainMove $move): array
    {
        return array_values($move->items()->pluck('domain_name')->map(fn (mixed $name): string => LocaleFormat::domain((string) $name))->all());
    }

    private function offer(DomainMove $move): void
    {
        $move->update([
            'status' => DomainMoveStatus::Offered,
            'offered_at' => now(),
            'expires_at' => now()->addDays(config()->integer('northname.portfolio.offer_days')),
        ]);

        $email = (string) $move->to_email;
        $reader = User::query()->where('email', $email)->first() ?? $move->startedBy()->first();
        $locale = $reader?->preferredLocale() ?? config()->string('app.locale');

        DB::afterCommit(fn () => Notification::route('mail', $email)->notify((new DomainsOffered($move))->locale($locale)));
        $this->tellGivers($move, DomainMoveNews::STARTED);
    }

    /**
     * The people who could stop it, or need to know how it ended.
     */
    private function tellGivers(DomainMove $move, string $kind): void
    {
        $people = $this->alerts->recipients($move->fromAccount()->firstOrFail());
        DB::afterCommit(fn () => Notification::send($people, new DomainMoveNews($kind, $move)));
    }

    /**
     * Whom the domains belong to, when they are in neither account: they hear of it from us.
     *
     * @param  list<Domain>  $domains
     */
    private function tellHolders(array $domains, Account $from, Account $to, bool $newHolder): void
    {
        $members = $from->users()->pluck('email')->merge($to->users()->pluck('email'))->map(fn (mixed $email): string => Str::lower((string) $email))->all();
        $theirs = [];

        foreach ($domains as $domain) {
            $email = Str::lower(trim((string) HolderChanges::present($domain)?->email));

            if ($email !== '' && ! in_array($email, $members, true)) {
                $theirs[$email][] = LocaleFormat::domain($domain->name);
            }
        }

        $locale = $from->firstOwner()?->preferredLocale() ?? config()->string('app.locale');

        DB::afterCommit(function () use ($theirs, $newHolder, $locale): void {
            foreach ($theirs as $email => $names) {
                Notification::route('mail', $email)->notify((new HolderOfMovedDomains($names, $newHolder))->locale($locale));
            }
        });
    }

    private function end(DomainMove $move, DomainMoveStatus $status, ?User $by, string $event): void
    {
        $ended = DomainMove::query()->whereKey($move->id)->where('status', DomainMoveStatus::Offered->value)
            ->update(['status' => $status->value, 'answered_by' => $status === DomainMoveStatus::Declined ? $by?->id : null, 'ended_at' => now()]);

        if ($ended === 1) {
            Audit::record($event, $by, ['move' => $move->uuid], (int) $move->getAttribute('from_account_id'));
        }

        $move->refresh();
    }

    /**
     * Every domain of the offer, still free to go.
     *
     * @return list<Domain>
     *
     * @throws ClientAreaProblem
     */
    private function ready(DomainMove $move, Account $from): array
    {
        $domains = [];

        foreach ($move->items()->with('domain')->get() as $item) {
            $domain = $item->domain;
            $obstacle = $this->obstacleTo($item, $move);

            if ($obstacle !== null || $domain === null || $domain->account_id !== $from->id) {
                throw new ClientAreaProblem(($obstacle ?? __('The domain is no longer in this account.')).' '.__('Nothing has moved. All the domains of an offer move together.'));
            }

            $domains[] = Domain::query()->lockForUpdate()->findOrFail($domain->id);
        }

        return $domains;
    }

    private function obstacleTo(DomainMoveItem $item, DomainMove $move): ?string
    {
        $domain = $item->domain;

        return $domain === null || $domain->account_id !== (int) $move->getAttribute('from_account_id')
            ? __(':domain is no longer in the account that offered it.', ['domain' => LocaleFormat::domain($item->domain_name)])
            : $this->obstacle($domain, $move);
    }

    /**
     * @return list<Domain>
     */
    private static function domains(DomainMove $move): array
    {
        return array_values(Domain::query()->whereIn('id', $move->items()->whereNotNull('domain_id')->pluck('domain_id'))->orderBy('name')->get()->all());
    }

    private static function openFor(Domain $domain, ?DomainMove $except): bool
    {
        return DomainMoveItem::query()
            ->where('domain_id', $domain->id)
            ->when($except !== null, fn (Builder $query): Builder => $query->where('domain_move_id', '!=', $except?->id))
            ->whereHas('move', fn (Builder $query): Builder => $query->whereIn('status', [DomainMoveStatus::Held->value, DomainMoveStatus::Offered->value]))
            ->exists();
    }

    /**
     * An offer is an email from us to whoever the giver names, so there is an end to them: so many a day from one account, and
     * to one address, whoever makes them.
     *
     * @throws ClientAreaProblem
     */
    private function guardNumber(Account $from, string $email): void
    {
        $today = DomainMove::query()->where('created_at', '>', now()->subDay());

        if ((clone $today)->where('from_account_id', $from->id)->count() >= config()->integer('northname.portfolio.offers_a_day')
            || (clone $today)->where('to_email', $email)->count() >= config()->integer('northname.portfolio.offers_to_one_a_day')) {
            throw new ClientAreaProblem(__('That is as much as we do in a day. Go on tomorrow, or write to us.'));
        }
    }

    /**
     * Something is being done to it at the registry, whose result belongs to the account that asked for it.
     */
    private function isBusy(Domain $domain): bool
    {
        return $domain->registryOperations()
            ->whereNotIn('type', array_map(fn (RegistryOperationType $type): string => $type->value, self::HARMLESS))
            ->whereIn('status', array_map(fn (RegistryOperationStatus $status): string => $status->value, DomainActions::OPEN))
            ->exists();
    }

    /**
     * @throws ClientAreaProblem
     */
    private function guardAnswer(DomainMove $move, User $by): void
    {
        if (! self::isFor($move, $by)) {
            throw new ClientAreaProblem(__('This offer is for somebody else.'));
        }

        if ($move->status !== DomainMoveStatus::Offered || $move->expires_at?->isPast() === true) {
            throw new ClientAreaProblem(__('This offer is over. Ask for a new one if you still want the domains.'));
        }
    }
}
