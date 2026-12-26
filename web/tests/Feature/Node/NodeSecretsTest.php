<?php

use App\Enums\NodeJobStatus;
use App\Filament\Pages\Settings\ManageRegistrySettings;
use App\Models\AuditLog;
use App\Models\NodeJob;
use App\Models\NodeStatus;
use App\Models\Setting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

function nodeSettingsCode(User $user, int $step = 0): string
{
    $google2fa = app(Google2FA::class);

    return $google2fa->oathTotp((string) $user->getAppAuthenticationSecret(), $google2fa->getTimestamp() + $step);
}

beforeEach(function () {
    $this->staff = User::factory()->staff()->withAppAuthentication()->create();
    $this->actingAs($this->staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('sends the EPP password sealed to node, which confirms it, and never stores it on this server', function () {
    $worker = simulatedNode();

    Livewire::test(ManageRegistrySettings::class)
        ->fillForm(['fi_epp_password' => 'Traficom-EPP-Pass-4455'])
        ->callAction('save', data: ['code' => nodeSettingsCode($this->staff)])
        ->assertNotified();

    $job = NodeJob::query()->sole();
    $payload = $job->payload;

    expect(Setting::query()->where('key', 'fi_epp_password')->exists())->toBeFalse()
        ->and($job->command)->toBe('config.set_secret')
        ->and($job->status)->toBe(NodeJobStatus::Pending)
        ->and((string) json_encode(DB::table('node_jobs')->get()))->not->toContain('Traficom-EPP-Pass-4455')
        ->and((string) json_encode($payload))->not->toContain('Traficom-EPP-Pass-4455')
        ->and(sodium_crypto_box_seal_open((string) base64_decode($payload['sealed']), sodium_crypto_box_keypair()))->toBeFalse();

    $this->get('/admin/settings/registries')->assertOk()->assertSee('waiting for its confirmation');

    $worker->work();

    expect($worker->secrets['fi_epp_password'] ?? null)->toBe('Traficom-EPP-Pass-4455')
        ->and(NodeStatus::current()?->secret('fi_epp_password'))->not->toBeNull()
        ->and($job->fresh()?->status)->toBe(NodeJobStatus::Completed)
        ->and(DB::table('node_jobs')->where('id', $job->id)->value('payload'))->toBeNull()
        ->and(AuditLog::query()->where('event', 'node.secret_applied')->count())->toBe(1)
        ->and(AuditLog::query()->where('event', 'settings.changed')->sole()->context['keys'] ?? [])->toContain('fi_epp_password')
        ->and((string) json_encode(AuditLog::query()->pluck('context')))->not->toContain('Traficom-EPP-Pass-4455');

    $this->get('/admin/settings/registries')
        ->assertOk()
        ->assertSee('On node since')
        ->assertDontSee('Traficom-EPP-Pass-4455');
});

it('does not trust a confirmation with the wrong fingerprint', function () {
    $worker = simulatedNode();
    $worker->tamperFingerprints = true;

    Livewire::test(ManageRegistrySettings::class)
        ->fillForm(['fi_epp_password' => 'Traficom-EPP-Pass-4455'])
        ->callAction('save', data: ['code' => nodeSettingsCode($this->staff)]);

    $worker->work();

    expect(NodeJob::query()->sole()->status)->toBe(NodeJobStatus::Failed)
        ->and(NodeJob::query()->sole()->error_code)->toBe('fingerprint_mismatch')
        ->and(NodeStatus::current()?->secret('fi_epp_password'))->toBeNull();
});

it('refuses to send the EPP password while node is offline', function () {
    simulatedNode();
    $this->travel(6)->minutes();

    Livewire::test(ManageRegistrySettings::class)
        ->fillForm(['fi_epp_password' => 'Traficom-EPP-Pass-4455'])
        ->callAction('save', data: ['code' => nodeSettingsCode($this->staff)])
        ->assertNotified();

    expect(NodeJob::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('event', 'settings.changed')->exists())->toBeFalse();
});
