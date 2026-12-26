<?php

namespace App\Filament\Resources\Drills\Pages;

use App\Drills\Drills;
use App\Enums\DrillKind;
use App\Enums\DrillResult;
use App\Filament\Resources\Drills\DrillResource;
use App\Models\Drill;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ManageRecords;

class ManageDrills extends ManageRecords
{
    protected static string $resource = DrillResource::class;

    public function getSubheading(): string
    {
        $last = Drills::lastRecovery();
        $months = config()->integer('northname.drills.every_months');

        return ($last === null
            ? 'The shop has never been rebuilt from its backup.'
            : "Last rebuilt from its backup on {$last->done_on->format('Y-m-d')}.")." Practise it every {$months} months: docs/runbooks/drills.md.";
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Record a drill')
                ->modalHeading('Record a drill')
                ->modalSubmitActionLabel('Write it down')
                ->createAnother(false)
                ->using(function (array $data): Drill {
                    $staff = Filament::auth()->user();
                    abort_unless($staff instanceof User, 403);

                    return app(Drills::class)->record(
                        $data['kind'] instanceof DrillKind ? $data['kind'] : DrillKind::from((string) $data['kind']),
                        $data['result'] instanceof DrillResult ? $data['result'] : DrillResult::from((string) $data['result']),
                        (string) $data['summary'],
                        is_string($data['notes'] ?? null) ? $data['notes'] : null,
                        is_numeric($data['minutes'] ?? null) ? (int) $data['minutes'] : null,
                        CarbonImmutable::parse((string) $data['done_on'], 'UTC'),
                        $staff,
                    );
                }),
        ];
    }
}
