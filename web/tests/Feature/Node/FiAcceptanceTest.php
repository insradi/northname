<?php

use App\Registry\BackendManager;
use App\Registry\Node\FiAcceptance;
use App\Settings\SettingsRepository;
use Illuminate\Support\Facades\File;

it('never runs against production settings', function () {
    $registry = app(BackendManager::class)->fake();
    app(SettingsRepository::class)->set('registries', 'fi_epp_sandbox', false, null);

    $this->artisan('registry:fi-acceptance')->assertExitCode(2);

    expect($registry->calls())->toBe([]);
});

it('never runs while the EPP worker works against production', function () {
    $registry = app(BackendManager::class)->fake();
    simulatedNode(environment: 'production');

    $this->artisan('registry:fi-acceptance')->assertExitCode(2);

    expect($registry->calls())->toBe([]);
});

it('runs every scenario and writes a report that shows each step against what it should do', function () {
    app(BackendManager::class)->fake();
    $report = storage_path('framework/testing/acceptance-'.bin2hex(random_bytes(4)).'.md');

    // The fake registry is not Traficom, so some steps come out differently: the run must say so and fail.
    $this->artisan('registry:fi-acceptance', ['--report' => $report])->assertExitCode(1);

    $markdown = File::get($report);
    File::delete($report);

    expect($markdown)->toContain('## 1. Register a domain for a Finnish company')
        ->toContain('## 7. Another holder')
        ->toContain('## 8. Domains that are not ours')
        ->toContain('| name is free | available | available |')
        ->toContain('**FAIL**')
        ->not->toContain('031294-311W');
});

it('builds the report from the steps it is given', function () {
    $markdown = FiAcceptance::markdown([
        ['scenario' => 'A', 'step' => 'one', 'expected' => 'ok', 'actual' => 'ok', 'passed' => true, 'seconds' => 1.23],
        ['scenario' => 'A', 'step' => 'two', 'expected' => 'yes', 'actual' => 'a|b', 'passed' => false, 'seconds' => 0.5],
    ], 'Title');

    expect($markdown)->toContain('1 of 2 steps behaved as expected.')
        ->toContain('| one | ok | ok | 1.2 s | pass |')
        ->toContain('| two | yes | a\|b | 0.5 s | **FAIL** |');
});
