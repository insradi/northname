<?php

namespace App\Privacy\Rules;

use App\Models\Invitation;
use App\Privacy\Period;
use App\Privacy\RetentionRule;
use Carbon\CarbonImmutable;

/**
 * Who invited whom (P71), once it is settled. One that never comes to anything is settled after `northname.invitations.months`.
 * The credit itself is part of the bookkeeping.
 */
final class SettledInvitations implements RetentionRule
{
    public function key(): string
    {
        return 'settled_invitations';
    }

    public function data(): string
    {
        return __('Which account was opened through whose invitation, after the credit was given or it came to nothing');
    }

    public function period(): string
    {
        return Period::months(config()->integer('northname.retention.invitation_months'));
    }

    public function reason(): string
    {
        return __('For questions about the credit, and to see when somebody invites themselves.');
    }

    public function apply(CarbonImmutable $now): int
    {
        return Invitation::query()->where('settled_at', '<', $now->subMonths(config()->integer('northname.retention.invitation_months')))->delete();
    }
}
