<?php

namespace App\Filament\Resources\AbuseReports;

use App\Enums\StaffAbility;
use App\Filament\Resources\AbuseReports\Pages\ListRestrictedAbuseReports;
use App\Filament\Resources\AbuseReports\Pages\ViewRestrictedAbuseReport;
use App\Support\StaffAccess;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

/**
 * Admin → Abuse → Restricted reports (P48): reports of child sexual abuse material, apart from the ordinary queue and
 * open only to roles that may handle them (owners). The addresses are shown as text, the holder is never notified,
 * and the report goes to the police or a hotline.
 */
class RestrictedAbuseReportResource extends AbuseReportResource
{
    protected static bool $restricted = true;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldExclamation;

    protected static ?string $slug = 'abuse-reports-restricted';

    protected static ?string $navigationLabel = 'Restricted reports';

    protected static ?int $navigationSort = 2;

    public static function getModelLabel(): string
    {
        return 'restricted abuse report';
    }

    public static function canViewAny(): bool
    {
        return StaffAccess::allows(StaffAbility::HandleRestrictedReports);
    }

    public static function canView(Model $record): bool
    {
        return StaffAccess::allows(StaffAbility::HandleRestrictedReports);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRestrictedAbuseReports::route('/'),
            'view' => ViewRestrictedAbuseReport::route('/{record}'),
        ];
    }
}
