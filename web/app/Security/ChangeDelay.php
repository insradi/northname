<?php

namespace App\Security;

use App\Enums\AccountRole;
use App\Enums\ApiErrorCode;
use App\Enums\DelayedChangeKind;
use App\Enums\DelayedChangeStatus;
use App\Enums\DomainStatus;
use App\Enums\RegistryOperationType;
use App\Models\Account;
use App\Models\BulkRun;
use App\Models\DelayedChange;
use App\Models\DelayedChangeConfirmation;
use App\Models\Domain;
use App\Models\DomainMove;
use App\Models\HolderChange;
use App\Models\User;
use App\Notifications\ChangeDelayed;
use App\Notifications\DelayedChangeClosed;
use App\Portfolio\BulkRuns;
use App\Portfolio\BulkTexts;
use App\Portfolio\DomainMoves;
use App\Portfolio\HolderChanges;
use App\Registry\Pipeline\OperationQueue;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use LogicException;

/**
 * The change delay (P49), an account's own choice: while it is on, a change that could hand the account or a domain
 * to someone else waits `northname.security.change_delay_hours` (24) before it is made. Every owner gets an email
 * with a link to cancel it, and one to confirm it; once all of them have confirmed, it goes ahead at once.
 *
 * Held: nameservers, a transfer code, unlocking, removing a member, taking the owner role from someone, and turning
 * the delay off. Turning it on is immediate. The change is checked again when it goes ahead (the domain still active,
 * the member still there, the account not frozen), and if it can't be made the owners are told why.
 *
 * Also a new holder, domains given to another account, and new nameservers or unlocking for many domains at once, which
 * wait as one change (P66). Those keep their own records in App\Portfolio; here is only when they go ahead.
 */
class ChangeDelay
{
    public function __construct(private readonly OperationQueue $operations) {}

    public function applies(Account $account): bool
    {
        return $account->delaysChanges();
    }

    public static function hours(): int
    {
        return config()->integer('northname.security.change_delay_hours');
    }

    /**
     * @param  array<string, mixed>  $payload  What to do when it goes ahead; never a secret
     *
     * @throws SecurityProblem
     */
    public function hold(Account $account, ?Domain $domain, User $by, DelayedChangeKind $kind, array $payload = []): DelayedChange
    {
        $waiting = $account->delayedChanges()
            ->where('status', DelayedChangeStatus::Waiting->value)
            ->where('kind', $kind->value)
            ->where('domain_id', $domain?->id)
            ->get()
            ->contains(function (DelayedChange $change) use ($payload): bool {
                $held = $change->getAttribute('payload');
                $held = is_array($held) ? $held : [];

                // Two members, two moves or two runs are different changes of the same kind.
                foreach (['member', 'move', 'bulk'] as $about) {
                    if (($held[$about] ?? null) !== ($payload[$about] ?? null)) {
                        return false;
                    }
                }

                return true;
            });

        if ($waiting) {
            throw new SecurityProblem(__('A change like this is already waiting for the owners. Cancel it first if you want a different one.'), ApiErrorCode::ChangePending);
        }

        $change = DelayedChange::create([
            'account_id' => $account->id,
            'domain_id' => $domain?->id,
            'requested_by' => $by->id,
            'kind' => $kind,
            'payload' => $payload === [] ? null : $payload,
            'status' => DelayedChangeStatus::Waiting,
            'effective_at' => now()->addHours(self::hours()),
        ]);

        Audit::record('security.change_delayed', $by, ['change' => $change->uuid, 'kind' => $kind->value, 'domain' => $domain?->name], $account->id);

        foreach ($this->owners($account) as $owner) {
            $owner->notify(new ChangeDelayed($change));
        }

        return $change;
    }

    /**
     * An owner confirms from the link in their email. Returns whether that was the last confirmation it needed, in
     * which case the change has gone ahead.
     *
     * @throws SecurityProblem
     */
    public function confirm(DelayedChange $change, User $owner): bool
    {
        $account = $change->account()->firstOrFail();

        if ($owner->roleIn($account) !== AccountRole::Owner) {
            throw new SecurityProblem(__('Only the account’s owners can confirm a waiting change.'));
        }

        $everyone = DB::transaction(function () use ($change, $owner, $account): bool {
            $locked = DelayedChange::query()->lockForUpdate()->findOrFail($change->id);

            if ($locked->status !== DelayedChangeStatus::Waiting) {
                throw new SecurityProblem(__('This change is no longer waiting.'));
            }

            DelayedChangeConfirmation::query()->firstOrCreate(['delayed_change_id' => $locked->id, 'user_id' => $owner->id]);

            $confirmed = $locked->confirmations()->pluck('user_id')->all();

            return array_diff($this->owners($account)->pluck('id')->all(), $confirmed) === [];
        });

        Audit::record('security.change_confirmed', $owner, ['change' => $change->uuid], $account->id);

        if ($everyone) {
            $this->apply($change);
        }

        return $everyone;
    }

    /**
     * Any owner, or whoever asked for the change.
     *
     * @throws SecurityProblem
     */
    public function cancel(DelayedChange $change, User $by): void
    {
        $account = $change->account()->firstOrFail();

        if ($by->roleIn($account) !== AccountRole::Owner && (int) $change->getAttribute('requested_by') !== $by->id) {
            throw new SecurityProblem(__('Only the account’s owners, or whoever asked for the change, can cancel it.'));
        }

        DB::transaction(function () use ($change, $by): void {
            $locked = DelayedChange::query()->lockForUpdate()->findOrFail($change->id);

            if ($locked->status !== DelayedChangeStatus::Waiting) {
                throw new SecurityProblem(__('This change is no longer waiting.'));
            }

            $locked->update(['status' => DelayedChangeStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $by->id]);
            $this->drop($locked);
        });

        Audit::record('security.change_cancelled', $by, ['change' => $change->uuid], $account->id);

        Notification::send($this->told($change->refresh()), new DelayedChangeClosed($change, DelayedChangeClosed::CANCELLED, $by->name));
    }

    /**
     * Changes whose time has come (`security:apply-delayed-changes`, every five minutes).
     */
    public function applyDue(): int
    {
        $due = DelayedChange::query()
            ->where('status', DelayedChangeStatus::Waiting->value)
            ->where('effective_at', '<=', now())
            ->orderBy('id')
            ->get();

        foreach ($due as $change) {
            $this->apply($change);
        }

        return $due->count();
    }

    public function apply(DelayedChange $change): void
    {
        $claimed = DB::transaction(function () use ($change): bool {
            $locked = DelayedChange::query()->lockForUpdate()->findOrFail($change->id);

            if ($locked->status !== DelayedChangeStatus::Waiting) {
                return false;
            }

            // Claimed before it is made, so it is made once.
            $locked->update(['status' => DelayedChangeStatus::Applied, 'applied_at' => now()]);

            return true;
        });

        if (! $claimed) {
            return;
        }

        $change->refresh();

        try {
            $this->make($change);
        } catch (SecurityProblem|LogicException $problem) {
            $change->update(['status' => DelayedChangeStatus::Failed, 'failure' => Str::limit($problem->getMessage(), 250)]);
            Audit::record('security.change_failed', null, ['change' => $change->uuid, 'kind' => $change->kind->value], $change->account_id);
            Notification::send($this->told($change), new DelayedChangeClosed($change, DelayedChangeClosed::FAILED, null, $problem->getMessage()));

            return;
        }

        Audit::record('security.change_applied', null, ['change' => $change->uuid, 'kind' => $change->kind->value], $change->account_id);
    }

    /**
     * What the person who asked for a held change is told.
     */
    public static function heldMessage(DelayedChange $change): string
    {
        $effective = $change->getAttribute('effective_at');

        return __('This account waits :hours hours before a change like this. The owners have been emailed: it goes ahead on :date unless one of them cancels it, or sooner once all of them have confirmed it.', [
            'hours' => self::hours(),
            'date' => $effective instanceof CarbonInterface ? LocaleFormat::dateTime($effective) : '?',
        ]);
    }

    /**
     * What the change does, in the reader's language.
     */
    public static function describe(DelayedChange $change): string
    {
        $payload = $change->getAttribute('payload');
        $payload = is_array($payload) ? $payload : [];
        $domain = $change->domain()->first();
        $name = $domain === null ? '' : LocaleFormat::domain($domain->name);
        $member = isset($payload['member']) && is_int($payload['member']) ? User::query()->find($payload['member']) : null;

        return match ($change->kind) {
            DelayedChangeKind::Nameservers => __('Change the nameservers of :domain to :nameservers', [
                'domain' => $name,
                'nameservers' => implode(', ', array_map(
                    fn (mixed $nameserver): string => is_array($nameserver) && is_string($nameserver['hostname'] ?? null) ? $nameserver['hostname'] : '',
                    is_array($payload['nameservers'] ?? null) ? $payload['nameservers'] : [],
                )),
            ]),
            DelayedChangeKind::TransferCode => __('Ask the registry for a transfer code for :domain', ['domain' => $name]),
            DelayedChangeKind::Unlock => __('Unlock :domain for transfer', ['domain' => $name]),
            DelayedChangeKind::RemoveMember => __('Remove :name from the account', ['name' => $member === null ? '?' : $member->name]),
            DelayedChangeKind::DemoteOwner => __('Change :name from owner to :role', [
                'name' => $member === null ? '?' : $member->name,
                'role' => AccountRole::tryFrom(is_string($payload['role'] ?? null) ? $payload['role'] : '')?->label() ?? '?',
            ]),
            DelayedChangeKind::ChangeDelayOff => __('Turn off the change delay'),
            DelayedChangeKind::Holder => __('Make :name the holder of :domain', [
                'name' => HolderChange::query()->where('uuid', self::about($payload, 'holder_change'))->first()?->contact()->first()?->displayName() ?? '?',
                'domain' => $name,
            ]),
            DelayedChangeKind::MoveDomains => self::describeMove(DomainMove::query()->where('uuid', self::about($payload, 'move'))->first()),
            DelayedChangeKind::Bulk => self::describeRun(BulkRun::query()->where('uuid', self::about($payload, 'bulk'))->first()),
        };
    }

    private static function describeMove(?DomainMove $move): string
    {
        return $move === null ? '?' : __('Offer :domains to :email', ['domains' => implode(', ', DomainMoves::names($move)), 'email' => (string) $move->to_email]);
    }

    private static function describeRun(?BulkRun $run): string
    {
        if ($run === null) {
            return '?';
        }

        $names = $run->items()->pluck('domain_name')->map(fn (mixed $name): string => LocaleFormat::domain((string) $name))->implode(', ');
        $hosts = $run->details['nameservers'] ?? [];
        $hosts = is_array($hosts) ? implode(', ', array_filter($hosts, is_string(...))) : '';

        return BulkTexts::title($run->action, $run->items()->count()).($hosts === '' ? '' : " ({$hosts})").': '.Str::limit($names, 1500);
    }

    /**
     * Which holder change, move or run a held change is about.
     *
     * @param  array<array-key, mixed>  $payload
     */
    private static function about(array $payload, string $key): string
    {
        return is_string($payload[$key] ?? null) ? $payload[$key] : '';
    }

    /**
     * @return Collection<int, User>
     */
    public function owners(Account $account): Collection
    {
        return $account->users()->wherePivot('role', AccountRole::Owner->value)->orderBy('users.id')->get();
    }

    /**
     * @throws SecurityProblem
     * @throws LogicException The registry queue refuses to unlock or give a code for a frozen account
     */
    private function make(DelayedChange $change): void
    {
        $account = $change->account()->firstOrFail();
        $payload = $change->getAttribute('payload');
        $payload = is_array($payload) ? $payload : [];

        switch ($change->kind) {
            case DelayedChangeKind::Nameservers:
                $this->queueForDomain($change, RegistryOperationType::SetNameservers, ['nameservers' => is_array($payload['nameservers'] ?? null) ? $payload['nameservers'] : []]);
                break;

            case DelayedChangeKind::TransferCode:
                $this->queueForDomain($change, RegistryOperationType::AuthCode, []);
                break;

            case DelayedChangeKind::Unlock:
                $this->queueForDomain($change, RegistryOperationType::SetLock, ['locked' => false]);
                break;

            case DelayedChangeKind::RemoveMember:
                $member = $this->member($account, $payload);
                $this->keepAnOwner($account, $member);
                $account->users()->detach($member->id);
                Audit::record('account.member_removed', null, ['member' => $member->id, 'delayed_change' => $change->uuid], $account->id);
                break;

            case DelayedChangeKind::DemoteOwner:
                $member = $this->member($account, $payload);
                $role = AccountRole::tryFrom(is_string($payload['role'] ?? null) ? $payload['role'] : '') ?? AccountRole::Technical;
                $this->keepAnOwner($account, $member);
                $account->users()->updateExistingPivot($member->id, ['role' => $role->value]);
                Audit::record('account.member_role_changed', null, ['member' => $member->id, 'from' => AccountRole::Owner->value, 'to' => $role->value, 'delayed_change' => $change->uuid], $account->id);
                break;

            case DelayedChangeKind::ChangeDelayOff:
                $account->update(['change_delay' => false]);
                Audit::record('account.change_delay_off', null, ['delayed_change' => $change->uuid], $account->id);
                break;

                // Found when they are needed: they hold changes themselves, and couldn't be made without this one.
            case DelayedChangeKind::Holder:
                app(HolderChanges::class)->release(self::about($payload, 'holder_change'));
                break;

            case DelayedChangeKind::MoveDomains:
                app(DomainMoves::class)->release(self::about($payload, 'move'));
                break;

            case DelayedChangeKind::Bulk:
                app(BulkRuns::class)->release(self::about($payload, 'bulk'));
                break;
        }
    }

    /**
     * A cancelled change that has a record of its own ends that too.
     */
    private function drop(DelayedChange $change): void
    {
        $payload = $change->getAttribute('payload');
        $payload = is_array($payload) ? $payload : [];

        match ($change->kind) {
            DelayedChangeKind::Holder => app(HolderChanges::class)->drop(self::about($payload, 'holder_change')),
            DelayedChangeKind::MoveDomains => app(DomainMoves::class)->drop(self::about($payload, 'move')),
            DelayedChangeKind::Bulk => app(BulkRuns::class)->drop(self::about($payload, 'bulk')),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $request
     *
     * @throws SecurityProblem
     * @throws LogicException
     */
    private function queueForDomain(DelayedChange $change, RegistryOperationType $type, array $request): void
    {
        $domain = $change->domain()->first();

        if ($domain === null || $domain->status !== DomainStatus::Active) {
            throw new SecurityProblem(__('The domain is no longer active, so the change could not be made.'));
        }

        // A frozen account's domains stay locked: the queue refuses unlocking and transfer codes (LogicException).
        $this->operations->queue($domain->tld()->firstOrFail()->backend, $type, $request, $domain, null, 'delayed_change:'.$change->id);
    }

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws SecurityProblem
     */
    private function member(Account $account, array $payload): User
    {
        $member = isset($payload['member']) && is_int($payload['member']) ? User::query()->find($payload['member']) : null;

        if ($member === null || $member->roleIn($account) === null) {
            throw new SecurityProblem(__('That person is no longer in the account.'));
        }

        return $member;
    }

    /**
     * @throws SecurityProblem
     */
    private function keepAnOwner(Account $account, User $member): void
    {
        if ($member->roleIn($account) === AccountRole::Owner && $this->owners($account)->count() === 1) {
            throw new SecurityProblem(__('An account needs at least one owner. Make someone else an owner first.'));
        }
    }

    /**
     * Who hears how a waiting change ended: the owners and whoever asked for it.
     *
     * @return Collection<int, User>
     */
    private function told(DelayedChange $change): Collection
    {
        $people = $this->owners($change->account()->firstOrFail());
        $requester = $change->requestedBy()->first();

        if ($requester !== null) {
            $people->push($requester);
        }

        return $people->unique('id')->values();
    }
}
