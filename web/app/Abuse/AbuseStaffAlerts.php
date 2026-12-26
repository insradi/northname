<?php

namespace App\Abuse;

use App\Enums\StaffAbility;
use App\Models\AbuseReport;
use App\Models\User;
use App\Support\StaffAccess;
use Filament\Notifications\Notification;

/**
 * Tells staff about abuse reports in the admin (P48): a new one, and one nobody has taken by its deadline. Reports of
 * child sexual abuse material reach only the roles that handle the restricted queue.
 */
class AbuseStaffAlerts
{
    public function received(AbuseReport $report): void
    {
        $this->tell($report, Notification::make()->warning()
            ->title('New abuse report '.$report->reference())
            ->body($this->summary($report).' Review it by '.$report->respond_by->format('Y-m-d H:i').' UTC.'));
    }

    public function overdue(AbuseReport $report): void
    {
        $this->tell($report, Notification::make()->danger()
            ->title('Abuse report '.$report->reference().' is past its deadline')
            ->body($this->summary($report).' It had to be reviewed by '.$report->respond_by->format('Y-m-d H:i').' UTC and nobody has taken it yet.'));
    }

    private function summary(AbuseReport $report): string
    {
        return $report->category->getLabel().' on '.$report->domain_name
            .($report->reporter_is_authority ? ', reported by an authority' : '').'.';
    }

    private function tell(AbuseReport $report, Notification $notification): void
    {
        $ability = $report->isRestricted() ? StaffAbility::HandleRestrictedReports : StaffAbility::SupportCustomers;
        $staff = User::query()->where('is_staff', true)->get()->filter(fn (User $user): bool => StaffAccess::allows($ability, $user));

        if ($staff->isNotEmpty()) {
            $notification->sendToDatabase($staff);
        }
    }
}
