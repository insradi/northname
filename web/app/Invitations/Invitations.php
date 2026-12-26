<?php

namespace App\Invitations;

use App\Enums\InvitationStatus;
use App\Models\Account;
use App\Models\Invitation;
use App\Settings\Groups\BillingSettings;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Customers who bring others (P71): every account has a link, and whoever opens an account through it is an invitation. What comes
 * of it, and when, is InvitationRewards' business.
 *
 * The link sets no cookie of its own. Its code waits in the visitor's session until they open an account, and the page says that
 * it is there; who comes back another day opens the link again.
 */
class Invitations
{
    /** Where the code waits in the session. */
    public const SESSION_KEY = 'invitation';

    /** Without letters and digits that look alike. */
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function __construct(private readonly BillingSettings $settings) {}

    /**
     * Whether there is anything to get for bringing somebody (Settings → Billing). Off until a shop decides to give money away.
     */
    public function offered(): bool
    {
        return $this->settings->invitationsEnabled() && ($this->settings->invitationInviterCents() > 0 || $this->settings->invitationInvitedCents() > 0);
    }

    /**
     * What a new invitation promises.
     *
     * @return array{inviter_cents: int, invited_cents: int, least_order_cents: int}
     */
    public function terms(): array
    {
        return [
            'inviter_cents' => $this->settings->invitationInviterCents(),
            'invited_cents' => $this->settings->invitationInvitedCents(),
            'least_order_cents' => $this->settings->invitationLeastOrderCents(),
        ];
    }

    /**
     * The account's own link. It gets its code the first time somebody asks for it.
     */
    public function link(Account $account): string
    {
        $code = $account->getAttribute('invitation_code');

        while (! is_string($code)) {
            try {
                // Only if it has none yet: the page may be open twice.
                Account::query()->whereKey($account->id)->whereNull('invitation_code')->update(['invitation_code' => self::newCode()]);
            } catch (UniqueConstraintViolationException) {
                continue;
            }

            $code = Account::query()->whereKey($account->id)->value('invitation_code');
        }

        return route('invitation', ['code' => $code]);
    }

    /**
     * Whose link it is, if they may still invite.
     */
    public function inviter(string $code): ?Account
    {
        return Account::query()
            ->where('invitation_code', mb_strtoupper($code))
            ->whereNull('closed_at')
            ->whereNull('frozen_at')
            ->first();
    }

    /**
     * An account has been opened. If its owner came through a link, that is an invitation from now on.
     */
    public function accept(Account $invited, mixed $code): ?Invitation
    {
        $inviter = is_string($code) && $this->offered() ? $this->inviter($code) : null;

        return $inviter === null || $inviter->is($invited) ? null : Invitation::create([
            'inviter_account_id' => $inviter->id,
            'invited_account_id' => $invited->id,
            'status' => InvitationStatus::Waiting,
            ...$this->terms(),
        ]);
    }

    /**
     * How an account's invitations are doing: numbers only, because who came is nobody else's business.
     *
     * @return array{joined: int, waiting: int, earned_cents: int}
     */
    public function numbers(Account $account): array
    {
        $invitations = Invitation::query()->where('inviter_account_id', $account->id);

        return [
            'joined' => (clone $invitations)->count(),
            'waiting' => (clone $invitations)->whereIn('status', [InvitationStatus::Waiting->value, InvitationStatus::Review->value])->count(),
            'earned_cents' => (int) (clone $invitations)->where('status', InvitationStatus::Paid->value)->sum('inviter_cents'),
        ];
    }

    private static function newCode(): string
    {
        return implode('', array_map(fn (): string => self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)], range(1, 8)));
    }
}
