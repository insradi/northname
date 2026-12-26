<?php

use App\Enums\StaffAbility;
use App\Enums\StaffRole;
use App\Filament\Pages\Settings\ManageRegistrySettings;
use App\Filament\Resources\Staff\Pages\ListStaff;
use App\Filament\Resources\TldCosts\Pages\ListTldCosts;
use App\Filament\Resources\Tlds\TldResource;
use App\Filament\StaffActions;
use App\Models\AuditLog;
use App\Models\Tld;
use App\Models\TldCost;
use App\Models\User;
use App\Security\StaffRoles;
use App\Support\Audit;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * P55: staff roles. Owners do everything. Support handles customers, orders and registry work, but no refunds,
 * settings or freezes. Finance handles payments, refunds and invoices, but no settings. Read-only changes nothing.
 */

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function staffWithRole(StaffRole $role): User
{
    return User::factory()->staff($role)->withAppAuthentication()->create();
}

it('gives each role exactly its abilities', function () {
    $expected = [
        'owner' => StaffAbility::cases(),
        'support' => [StaffAbility::View, StaffAbility::SupportCustomers, StaffAbility::ManageRegistry],
        'finance' => [StaffAbility::View, StaffAbility::RecordPayments, StaffAbility::Refund, StaffAbility::Freeze, StaffAbility::ManageOwnRenewals],
        'read_only' => [StaffAbility::View],
    ];

    foreach (StaffRole::cases() as $role) {
        foreach (StaffAbility::cases() as $ability) {
            expect($role->allows($ability))->toBe(in_array($ability, $expected[$role->value], true), "{$role->value}: {$ability->value}");
        }
    }
});

it('gives every custom action in the admin an ability', function () {
    $names = [];

    foreach (File::allFiles(app_path('Filament')) as $file) {
        preg_match_all("/(?<![A-Za-z])Action::make\\('([A-Za-z_.-]+)'\\)/", $file->getContents(), $matches);
        array_push($names, ...$matches[1]);
    }

    $names = array_unique($names);

    expect(count($names))->toBeGreaterThan(40)
        ->and(array_values(array_diff($names, array_keys(StaffActions::ABILITIES), array_keys(StaffActions::GUARDED_ELSEWHERE))))->toBe([])
        ->and(array_values(array_diff(array_keys(StaffActions::ABILITIES), $names)))->toBe([]);
});

it('lets each role use exactly the actions its abilities allow, and customers none', function () {
    foreach (StaffRole::cases() as $role) {
        $this->actingAs(staffWithRole($role));

        foreach (StaffActions::ABILITIES as $name => $ability) {
            expect(Action::make($name)->isAuthorized())->toBe($role->allows($ability), "{$role->value} and {$name}");
        }
    }

    $this->actingAs(User::factory()->create());

    foreach (array_keys(StaffActions::ABILITIES) as $name) {
        expect(Action::make($name)->isAuthorized())->toBeFalse();
    }
});

it('keeps everyone but owners out of settings, and lets only owners change the catalogue', function () {
    $owner = staffWithRole(StaffRole::Owner);
    $cost = new TldCost;
    $cost->forceFill(['tld_id' => Tld::factory()->create()->id, 'action' => 'renew', 'years' => 1, 'cost_cents' => 1200, 'currency' => 'EUR', 'source' => 'manual'])->save();

    $this->actingAs($owner)->get(ManageRegistrySettings::getUrl())->assertOk();
    expect(TldResource::canCreate())->toBeTrue();
    Livewire::test(ListTldCosts::class)->assertActionVisible('create')->assertTableActionVisible('delete', $cost);

    foreach ([StaffRole::Support, StaffRole::Finance, StaffRole::ReadOnly] as $role) {
        $this->actingAs(staffWithRole($role))->get(ManageRegistrySettings::getUrl())->assertForbidden();
        $this->get(TldResource::getUrl('index'))->assertOk();

        expect(TldResource::canCreate())->toBeFalse();
        // Filament's own buttons follow the policies too.
        Livewire::test(ListTldCosts::class)->assertActionHidden('create')->assertTableActionHidden('delete', $cost);
    }
});

it('lets only owners change roles, audited with the role, and always keeps an owner', function () {
    $owner = staffWithRole(StaffRole::Owner);
    $member = staffWithRole(StaffRole::ReadOnly);

    $this->actingAs($owner);

    Livewire::test(ListStaff::class)
        ->callTableAction('changeStaffRole', $member, ['role' => StaffRole::Finance->value])
        ->assertHasNoTableActionErrors();

    $entry = AuditLog::query()->where('event', 'staff.role_changed')->sole();

    expect($member->refresh()->staff_role)->toBe(StaffRole::Finance)
        ->and($entry->getAttribute('actor_role'))->toBe('owner')
        ->and($entry->getAttribute('context'))->toMatchArray(['from' => 'read_only', 'to' => 'finance']);

    expect(fn () => app(StaffRoles::class)->change($owner, StaffRole::Support, $owner))->toThrow(ValidationException::class);
    expect($owner->refresh()->staff_role)->toBe(StaffRole::Owner);

    $this->actingAs($member);

    Livewire::test(ListStaff::class)->assertTableActionHidden('changeStaffRole', $owner);
});

it('records the staff role in the audit log, and none for customers', function () {
    expect(Audit::record('p55.test', staffWithRole(StaffRole::Finance))->getAttribute('actor_role'))->toBe('finance')
        ->and(Audit::record('p55.test', User::factory()->create())->getAttribute('actor_role'))->toBeNull()
        ->and(Audit::record('p55.test')->getAttribute('actor_role'))->toBeNull();
});

it('opens Horizon to owners only', function () {
    expect(Gate::forUser(staffWithRole(StaffRole::Owner))->allows('viewHorizon'))->toBeTrue()
        ->and(Gate::forUser(staffWithRole(StaffRole::Finance))->allows('viewHorizon'))->toBeFalse();
});

it('invites new staff as read-only unless a role is given', function () {
    $this->artisan('northname:staff-invite', ['email' => 'new@example.com'])->assertSuccessful();
    $this->artisan('northname:staff-invite', ['email' => 'money@example.com', '--role' => 'finance'])->assertSuccessful();
    $this->artisan('northname:staff-invite', ['email' => 'boss@example.com', '--role' => 'boss'])->assertFailed();

    expect(User::query()->where('email', 'new@example.com')->sole()->staff_role)->toBe(StaffRole::ReadOnly)
        ->and(User::query()->where('email', 'money@example.com')->sole()->staff_role)->toBe(StaffRole::Finance)
        ->and(User::query()->where('email', 'boss@example.com')->exists())->toBeFalse();
});
