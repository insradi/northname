<?php

use App\Enums\AccountRole;
use App\Enums\AxTaskStatus;
use App\Enums\DomainContactRole;
use App\Enums\DomainStatus;
use App\Enums\RegistryBackend;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Models\Account;
use App\Models\AxTask;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\Tld;
use App\Models\User;
use App\Notifications\DomainReady;
use App\Registry\Ax\AxTaskCompletion;
use App\Registry\Ax\AxTaskInstructions;
use App\Registry\Dynadot\DynadotBackend;
use App\Registry\Node\FiEppBackend;
use App\Registry\Ovh\OvhBackend;
use App\Registry\Pipeline\OperationQueue;
use App\Registry\RegistryError;
use App\Registry\RegistryErrorKind;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

/*
 * Restoring a domain from redemption (P42) at each registry. Dynadot's and OVH's APIs for it aren't confirmed, so a
 * person restores the domain in their panel; .fi has no redemption at all; .ax is a manual task like everything there.
 */

it('asks a person to restore a domain at Dynadot and OVH, and says why', function (string $backend) {
    try {
        app($backend)->restore('lapsed.com', CarbonImmutable::parse('2026-08-01'));
        $this->fail('A restore at this registry should wait for a person.');
    } catch (RegistryError $error) {
        expect($error->kind)->toBe(RegistryErrorKind::NeedsHuman)
            ->and($error->getMessage())->toContain('Restore lapsed.com by hand')
            ->and($error->getMessage())->toContain('Retry now');
    }
})->with([
    'Dynadot' => [DynadotBackend::class],
    'OVH' => [OvhBackend::class],
]);

it('refuses a restore at Traficom, where .fi has no redemption period', function () {
    expect(fn () => app(FiEppBackend::class)->restore('vanha.fi', CarbonImmutable::parse('2026-08-01')))
        ->toThrow(fn (RegistryError $error) => expect($error->kind)->toBe(RegistryErrorKind::Permanent)
            ->and($error->getMessage())->toContain('no redemption period'));
});

it('makes an .ax restore a task for staff, and finishes it with the expiry date they report', function () {
    fakeAxWhois();
    Notification::fake();

    $account = Account::factory()->create();
    $user = User::factory()->create();
    $account->users()->attach($user->id, ['role' => AccountRole::Owner->value]);
    $staff = User::factory()->staff()->create();
    $domain = Domain::factory()->create([
        'account_id' => $account->id,
        'tld_id' => Tld::factory()->ax()->create()->id,
        'name' => 'vanha.ax',
        'unicode_name' => 'vanha.ax',
        'status' => DomainStatus::Redemption,
        'expires_at' => CarbonImmutable::parse('2026-08-01'),
    ]);
    $domain->contacts()->attach(Contact::factory()->for($account)->create()->id, ['role' => DomainContactRole::Registrant->value]);

    $operation = app(OperationQueue::class)->queue(RegistryBackend::AxManual, RegistryOperationType::Restore, [
        'domain' => 'vanha.ax',
        'years' => 1,
        'current_expiry' => '2026-08-01',
    ], $domain);

    $task = AxTask::query()->sole();
    $instructions = app(AxTaskInstructions::class);

    expect($operation->fresh()->status)->toBe(RegistryOperationStatus::Waiting)
        ->and($instructions->title($task))->toBe('Restore vanha.ax from redemption, with a year\'s renewal')
        ->and($instructions->needs($task))->toBe(AxTaskInstructions::NEEDS_EXPIRY)
        ->and($instructions->data($task)['Should expire after the renewal'])->toBe('2027-08-01');

    app(AxTaskCompletion::class)->done($task, $staff, ['expires_at' => '2027-08-01']);

    expect($task->fresh()->status)->toBe(AxTaskStatus::Done)
        ->and($operation->fresh()->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($domain->fresh()->status)->toBe(DomainStatus::Active)
        ->and($domain->fresh()->expires_at->toDateString())->toBe('2027-08-01');

    Notification::assertSentTo($user, DomainReady::class, function (DomainReady $notification) use ($user): bool {
        $mail = $notification->toMail($user);

        return $notification->action === 'restore'
            && $mail->subject === 'Your domain vanha.ax has been restored'
            && str_contains(implode("\n", $mail->introLines), 'vanha.ax has been restored and renewed for a year.');
    });
});
