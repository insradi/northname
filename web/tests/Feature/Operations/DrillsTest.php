<?php

use App\Drills\Drills;
use App\Enums\DrillKind;
use App\Enums\DrillResult;
use App\Enums\OwnRenewalCategory;
use App\Enums\StaffRole;
use App\Filament\Resources\Drills\Pages\ManageDrills;
use App\Models\AuditLog;
use App\Models\Drill;
use App\Models\OwnRenewal;
use App\Models\User;
use App\OwnRenewals\Detection;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * P56: the record of recovery drills, and the reminder to practise.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 10:00', 'UTC'));
});

it('reminds to practise: half a year after the shop was last brought back, and a month from now when it never was', function () {
    $due = function (): ?string {
        $found = app(Detection::class)->recoveryDrill();
        OwnRenewal::query()->updateOrCreate(['detector_key' => $found->key], ['title' => $found->title, 'category' => $found->category, 'due_on' => $found->dueOn]);

        return $found->dueOn?->toDateString();
    };

    expect($due())->toBe('2027-01-24')->and(app(Detection::class)->recoveryDrill()->detail)->toStartWith('The shop has never been rebuilt from its backup.');
    // The day stays where it is while nobody practises.
    $this->travel(20)->days();
    expect($due())->toBe('2027-01-24');

    $drills = app(Drills::class);
    // Talking about it proves nothing, and neither does a rebuild that failed.
    $drills->record(DrillKind::Tabletop, DrillResult::Worked, 'What if the storage is gone too?');
    $drills->record(DrillKind::Rebuild, DrillResult::Failed, 'The backup password was wrong');
    expect($due())->toBe('2027-01-24');
    $drills->record(DrillKind::Rebuild, DrillResult::Trouble, 'Rebuilt in containers', on: CarbonImmutable::parse('2027-01-10'));
    expect($due())->toBe('2027-07-10')
        ->and(app(Detection::class)->recoveryDrill()->detail)->toStartWith('Last done on 2027-01-10: Worked, with trouble.')
        ->and(OwnRenewalCategory::Drill->remindDays())->toBe([14, 0]);
});

it('takes the record of a rehearsal from `northname`', function () {
    $this->artisan('drill:record', ['kind' => 'rebuild', 'result' => 'worked', 'summary' => base64_encode('Koko kauppa: "uudet" palvelimet'), '--notes' => base64_encode("Rivi 1\nRivi 2"), '--minutes' => '95', '--encoded' => true])->assertSuccessful();

    expect(Drill::query()->sole())
        ->kind->toBe(DrillKind::Rebuild)
        ->summary->toBe('Koko kauppa: "uudet" palvelimet')
        ->notes->toBe("Rivi 1\nRivi 2")
        ->duration()->toBe('1 h 35 min')
        ->done_on->toDateString()->toBe('2026-12-24')
        ->recorder->toBeNull()
        ->and(AuditLog::query()->where('event', 'drill.recorded')->count())->toBe(1);

    foreach ([['kind' => 'nap', 'result' => 'worked', 'summary' => 'x'], ['kind' => 'rebuild', 'result' => 'fine', 'summary' => 'x'], ['kind' => 'rebuild', 'result' => 'worked', 'summary' => ' '], ['kind' => 'rebuild', 'result' => 'worked', 'summary' => '%%%', '--encoded' => true]] as $wrong) {
        $this->artisan('drill:record', $wrong)->assertFailed();
    }

    expect(Drill::query()->count())->toBe(1);
});

it('lets owners write in the record, everybody read it, and nobody change it', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $owner = User::factory()->staff()->withAppAuthentication()->create(['name' => 'Omistaja']);
    $this->actingAs($owner);

    Livewire::test(ManageDrills::class)
        ->assertSee('The shop has never been rebuilt from its backup.')
        ->callAction('create', ['kind' => 'rebuild', 'result' => 'trouble', 'done_on' => '2026-12-23', 'minutes' => 60, 'summary' => 'Rebuilt in containers', 'notes' => "The kit was <b>old</b>.\nPrint a new one."])
        ->assertHasNoActionErrors();
    $drill = Drill::query()->sole();
    expect($drill->recorder?->is($owner))->toBeTrue()->and($drill->duration())->toBe('1 h');

    // Not from the future.
    Livewire::test(ManageDrills::class)->callAction('create', ['kind' => 'other', 'result' => 'worked', 'done_on' => '2026-12-25', 'summary' => 'Tomorrow'])->assertHasActionErrors(['done_on']);

    $this->actingAs(User::factory()->staff(StaffRole::ReadOnly)->withAppAuthentication()->create());
    Livewire::test(ManageDrills::class)
        ->assertActionHidden('create')
        ->assertSeeInOrder(['Last rebuilt from its backup on 2026-12-23.', 'Rebuilt in containers', '1 h', 'Omistaja'])
        ->mountTableAction('view', $drill)
        ->assertMountedActionModalSee('The kit was <b>old</b>.');

    foreach (['update', 'delete'] as $change) {
        expect($owner->can($change, $drill))->toBeFalse();
    }
});
