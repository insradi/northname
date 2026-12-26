<?php

namespace App\Filament\Resources\Staff;

use App\Enums\StaffAbility;
use App\Enums\StaffRole;
use App\Filament\Resources\Staff\Pages\ListStaff;
use App\Models\User;
use App\Security\StaffRoles;
use App\Support\Audit;
use App\Support\StaffAccess;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Staff and their roles (P55). New staff come from `northname:staff-invite` (it prints a one-time link), so there is
 * no "create" here; owners change roles.
 */
class StaffResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?string $slug = 'staff';

    protected static ?string $navigationLabel = 'Staff';

    public static function getNavigationGroup(): ?string
    {
        return 'Security';
    }

    public static function getModelLabel(): string
    {
        return 'staff member';
    }

    public static function getPluralModelLabel(): string
    {
        return 'staff';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('is_staff', true);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('email')->searchable(),
                TextColumn::make('staff_role')->label('Role')->badge()->placeholder('Read-only'),
                IconColumn::make('two_factor')
                    ->label('Two-factor set up')
                    ->boolean()
                    ->state(fn (User $record): bool => $record->hasStaffMultiFactor()),
                IconColumn::make('wants_admin_emails')->label('Hears by email')->boolean(),
                TextColumn::make('last_login_at')->label('Last sign-in')->dateTime()->placeholder('-'),
            ])
            ->defaultSort('name')
            ->recordActions([ActionGroup::make([
                Action::make('changeStaffRole')
                    ->label('Change role')
                    ->icon(Heroicon::OutlinedKey)
                    ->schema([
                        Select::make('role')->label('Role')->options(StaffRole::class)->required(),
                    ])
                    ->fillForm(fn (User $record): array => ['role' => (StaffAccess::role($record) ?? StaffRole::ReadOnly)->value])
                    ->action(function (User $record, array $data): void {
                        $by = Filament::auth()->user();
                        abort_unless($by instanceof User, 403);

                        $role = $data['role'] instanceof StaffRole ? $data['role'] : StaffRole::from((string) $data['role']);
                        app(StaffRoles::class)->change($record, $role, $by);
                        Notification::make()->success()->title('Role changed.')->send();
                    }),
                Action::make('staffEmails')
                    ->label(fn (User $record): string => $record->wants_admin_emails ? 'Stop emails' : 'Send emails')
                    ->icon(fn (User $record): Heroicon => $record->wants_admin_emails ? Heroicon::OutlinedBellSlash : Heroicon::OutlinedBell)
                    ->visible(fn (User $record): bool => $record->is(Filament::auth()->user()) || StaffAccess::allows(StaffAbility::Configure))
                    ->requiresConfirmation()
                    ->modalDescription(fn (User $record): string => $record->wants_admin_emails
                        ? 'What waits in the admin is then only seen there. Monitoring alerts go to the addresses in Settings → Email all the same.'
                        : 'What they haven’t seen in the admin within a few minutes goes to '.$record->email.', only the headlines.')
                    ->action(function (User $record): void {
                        $by = Filament::auth()->user();
                        abort_unless($by instanceof User, 403);

                        $record->forceFill(['wants_admin_emails' => ! $record->wants_admin_emails])->save();
                        Audit::record('staff.emails_changed', $by, ['member' => $record->getKey(), 'emails' => $record->wants_admin_emails]);
                        Notification::make()->success()->title($record->wants_admin_emails ? 'They get emails.' : 'No more emails.')->send();
                    }),
            ])]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStaff::route('/'),
        ];
    }
}
