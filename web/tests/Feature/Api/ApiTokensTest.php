<?php

use App\Api\Tokens\ApiTokens;
use App\ClientArea\ClientAreaProblem;
use App\Enums\AccountRole;
use App\Enums\StaffRole;
use App\Filament\Resources\Accounts\Pages\ViewAccount;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\SecurityAlert;
use App\Privacy\AccountClosing;
use App\Privacy\DataExport;
use App\Security\SecurityAlerts;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

/*
 * P74: the page where customers make and revoke tokens for the API, and what their owners hear about it.
 */

beforeEach(function () {
    Notification::fake();
    apiWorld();
    ApiToken::query()->delete();
});

/**
 * @param  array<string, mixed>  $form
 */
function makeToken(User $user, array $form = []): TestResponse
{
    return test()->actingAs($user)->from(route('account.api'))->post(route('account.api.tokens.store'), $form + [
        'name' => 'Julkaisu', 'scopes' => ['domains:read', 'dns:write'], 'password' => 'password',
    ]);
}

it('makes a token that works, shows it once, and tells the owners', function () {
    $page = makeToken($this->user)->assertOk();
    $token = ApiToken::query()->sole();

    expect(preg_match('/<p class="secret">('.$token->id.'\|api_[A-Za-z0-9]{48})<\/p>/', $page->getContent(), $shown))->toBe(1)
        ->and($page->headers->get('Cache-Control'))->toContain('no-store')
        ->and($token->token)->toBe(hash('sha256', explode('|', $shown[1])[1]))
        ->and($token->abilities)->toBe(['domains:read', 'dns:write'])
        ->and($token->account_id)->toBe($this->account->id);

    expect(callApi('GET', '/account', token: $shown[1])->assertOk()->json('data.token.name'))->toBe('Julkaisu');

    // It is nowhere else: not on the page of tokens, and not in the log.
    $this->actingAs($this->user, 'web')->get(route('account.api'))->assertOk()->assertSee('Julkaisu')->assertDontSee($shown[1]);
    $log = AuditLog::query()->where('event', 'api_token.created')->sole();
    expect($log->context)->toMatchArray(['name' => 'Julkaisu', 'scopes' => ['domains:read', 'dns:write'], 'addresses' => []])
        ->and(json_encode($log->context))->not->toContain('api_');

    Notification::assertSentTo($this->user, function (SecurityAlert $alert): bool {
        $mail = $alert->toMail($this->user);

        return $alert->kind === SecurityAlerts::API_TOKEN_CREATED
            && $mail->subject === 'Security alert: a new API token for Oma Oy'
            && in_array('– Change DNS zones and their records', $mail->introLines, true)
            && $mail->actionUrl === route('account.api');
    });
});

it('asks who it is, again', function () {
    makeToken($this->user, ['password' => 'väärä'])->assertRedirect()->assertSessionHasErrorsIn('apiToken', ['password' => 'That password is not right.']);

    $careful = customerWithTwoFactor();
    $this->account->users()->attach($careful->id, ['role' => AccountRole::Owner->value]);
    makeToken($careful)->assertSessionHasErrorsIn('apiToken', ['password' => 'That authenticator code is not right.']);
    makeToken($careful, ['code' => currentTwoFactorCode($careful)])->assertOk();

    expect(ApiToken::query()->sole()->tokenable_id)->toBe($careful->id);
});

it('ends on the day it was given, and works only from the addresses it was given', function () {
    makeToken($this->user, ['expires_on' => now()->addDays(3)->toDateString(), 'addresses' => "203.0.113.7\n2001:db8::/48, 198.51.100.0/24"])->assertOk();
    $token = ApiToken::query()->sole();

    expect($token->expires_at->toDateTimeString())->toBe(now()->addDays(3)->endOfDay()->toDateTimeString())
        ->and($token->allowed_ips)->toBe(['203.0.113.7', '2001:db8::/48', '198.51.100.0/24']);

    $this->get(route('account.api'))->assertSee('Only from 203.0.113.7, 2001:db8::/48, 198.51.100.0/24')->assertSee('Not used yet');
});

it('refuses a form that makes no sense', function (array $form, string $field) {
    makeToken($this->user, $form)->assertSessionHasErrorsIn('apiToken', [$field]);
    expect(ApiToken::query()->exists())->toBeFalse();
})->with([
    'no name' => [['name' => ''], 'name'],
    'nothing it may do' => [['scopes' => []], 'scopes'],
    'something nobody may do' => [['scopes' => ['*']], 'scopes.0'],
    'a day gone by' => [['expires_on' => '2020-01-01'], 'expires_on'],
    'not an address' => [['addresses' => 'toimisto'], 'addresses'],
    'every address there is' => [['addresses' => '0.0.0.0/0'], 'addresses'],
    'a network too narrow' => [['addresses' => '203.0.113.0/33'], 'addresses'],
]);

it('makes only one when the page is loaded again', function () {
    makeToken($this->user)->assertOk();
    makeToken($this->user)->assertSessionHasErrorsIn('apiToken', ['name' => 'There is a token with this name already.']);

    expect(ApiToken::query()->count())->toBe(1);
});

it('offers each member what their role allows, and reading to start with', function () {
    $billing = User::factory()->create();
    $this->account->users()->attach($billing->id, ['role' => AccountRole::Billing->value]);

    $owner = $this->actingAs($this->user)->get(route('account.api'))->assertOk()->getContent();
    expect(preg_match_all('/name="scopes\[\]" value="([^"]+)" checked/', $owner, $ticked))->toBe(3)
        ->and($ticked[1])->toBe(['domains:read', 'dns:read', 'billing:read'])
        ->and($owner)->toContain('value="domains:transfer-key"');

    $this->actingAs($billing)->get(route('account.api'))->assertOk()
        ->assertSee('value="orders:write"', false)->assertDontSee('value="domains:transfer-key"', false)->assertDontSee('value="dns:write"', false);

    makeToken($billing, ['scopes' => ['dns:write']])->assertSessionHasErrorsIn('apiToken', ['name']);
    makeToken($billing, ['scopes' => ['orders:write']])->assertOk();
});

it('has a limit for an account', function () {
    config()->set('northname.api.tokens_per_account', 1);
    makeToken($this->user)->assertOk();
    makeToken($this->user, ['name' => 'Toinen'])->assertSessionHasErrorsIn('apiToken', ['name']);
});

it('shows members their own tokens and owners everybody’s, and lets them revoke those', function () {
    $technical = User::factory()->create(['name' => 'Tekla Tekninen']);
    $this->account->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);
    $token = apiToken($technical, $this->account, attributes: ['name' => 'Teklan']);
    apiToken($this->user, $this->account, attributes: ['name' => 'Omistajan']);

    $this->actingAs($technical)->get(route('account.api'))->assertSee('Teklan')->assertDontSee('Omistajan');
    $this->actingAs($this->user)->get(route('account.api'))->assertSee('Made by Tekla Tekninen');

    $owners = ApiToken::query()->where('name', 'Omistajan')->sole();
    $this->actingAs($technical)->from(route('account.api'))->delete(route('account.api.tokens.destroy', $owners))->assertSessionHasErrorsIn('apiTokenRevoke', ['token']);

    callApi('GET', '/account', token: $token)->assertOk();
    $this->actingAs($this->user, 'web')->delete(route('account.api.tokens.destroy', ApiToken::query()->where('name', 'Teklan')->sole()))
        ->assertRedirect(route('account.api'))->assertSessionHas('status', 'The token “Teklan” is revoked. Programs that still have it are turned away.');
    callApi('GET', '/account', token: $token)->assertUnauthorized();

    expect(AuditLog::query()->where('event', 'api_token.revoked')->sole()->context)->toMatchArray(['name' => 'Teklan', 'of' => $technical->id]);
    Notification::assertSentTo([$this->user, $technical], fn (SecurityAlert $alert): bool => $alert->kind === SecurityAlerts::API_TOKEN_REVOKED && $alert->details['by'] === $this->user->name);

    // Another account's token isn't there at all.
    [$stranger, $theirs] = clientAreaDomain($this->registry, 'muiden.com');
    apiToken($stranger, $theirs, attributes: ['name' => 'Vieras']);
    $this->actingAs($this->user, 'web')->delete(route('account.api.tokens.destroy', ApiToken::query()->where('name', 'Vieras')->sole()))->assertNotFound();
    expect(ApiToken::query()->where('name', 'Vieras')->exists())->toBeTrue();
});

it('goes with whoever closes their account, and is in what they can download', function () {
    apiToken($this->user, $this->account, attributes: ['name' => 'Viety', 'addresses' => [['address' => '203.0.113.9', 'seen' => '2026-12-01']]]);
    $this->account->webhooks()->create(['url' => 'https://shop.example.com/hooks', 'events' => ['order.paid'], 'secret' => 'whsec_salainen']);
    $export = app(DataExport::class)->for($this->user);

    expect($export['accounts'][0]['api_tokens'][0])->toMatchArray(['name' => 'Viety', 'used_from' => ['203.0.113.9']])
        ->and($export['accounts'][0]['webhooks'][0])->toMatchArray(['address' => 'https://shop.example.com/hooks', 'events' => ['order.paid'], 'on' => true])
        ->and(json_encode($export))->not->toContain('whsec_')->not->toContain(ApiToken::query()->sole()->token);

    // Everything that keeps an account open is out of the way.
    $this->zone->records()->delete();
    $this->zone->delete();
    $this->domain->update(['status' => 'transferred_out']);
    $this->account->ledgerEntries()->toBase()->delete();
    app(AccountClosing::class)->close($this->user, 'password', null);

    expect(ApiToken::query()->exists())->toBeFalse()
        ->and($this->account->webhooks()->exists())->toBeFalse();
});

it('lets staff who look after customers see and stop what does harm, and tells the owners that it was us', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $token = apiToken($this->user, $this->account, attributes: ['name' => 'Karannut', 'last_used_ip' => '203.0.113.99', 'last_used_at' => now()]);
    $this->account->webhooks()->create(['url' => 'https://muiden.example.com/hooks', 'events' => ['order.paid'], 'secret' => 'whsec_salainen']);
    $page = fn (StaffRole $role) => Livewire::actingAs(User::factory()->staff($role)->withAppAuthentication()->create())->test(ViewAccount::class, ['record' => $this->account->getRouteKey()]);

    $page(StaffRole::Finance)->assertSee(['Karannut', '203.0.113.99', 'muiden.example.com'])->assertDontSee('whsec_')
        ->assertActionHidden('revokeApiToken')->assertActionHidden('removeWebhook');

    $page(StaffRole::Support)->callAction('revokeApiToken', ['token' => ApiToken::query()->sole()->id, 'reason' => ''])->assertHasActionErrors(['reason' => 'required']);
    $page(StaffRole::Support)->callAction('revokeApiToken', ['token' => ApiToken::query()->sole()->id, 'reason' => 'Asks for every name there is.'])->assertHasNoActionErrors();
    $page(StaffRole::Support)->callAction('removeWebhook', ['webhook' => $this->account->webhooks()->sole()->id, 'reason' => 'Not their server.'])->assertHasNoActionErrors();

    expect(ApiToken::query()->exists())->toBeFalse()
        ->and($this->account->webhooks()->exists())->toBeFalse()
        ->and(AuditLog::query()->where('event', 'api_token.revoked')->sole()->context)->toMatchArray(['name' => 'Karannut', 'reason' => 'Asks for every name there is.'])
        ->and(AuditLog::query()->where('event', 'webhook.deleted')->sole()->context)->toMatchArray(['host' => 'muiden.example.com', 'reason' => 'Not their server.']);

    app('auth')->forgetGuards();
    callApi('GET', '/account', token: $token)->assertUnauthorized();

    foreach ([SecurityAlerts::API_TOKEN_REVOKED => 'Northname support revoked the API token “Karannut” for Oma Oy', SecurityAlerts::WEBHOOK_REMOVED => 'Northname support removed the webhook at muiden.example.com from Oma Oy'] as $kind => $text) {
        Notification::assertSentTo($this->user, fn (SecurityAlert $alert): bool => $alert->kind === $kind
            && str_starts_with((string) $alert->toMail($this->user)->introLines[0], $text)
            // Why is ours to know, and ours to tell when they ask.
            && ! str_contains((string) json_encode($alert->details), 'reason'));
    }

    // With nothing there, there is nothing to stop.
    $page(StaffRole::Support)->assertActionHidden('revokeApiToken')->assertActionHidden('removeWebhook');
});

it('reads addresses however they are typed', function () {
    expect(ApiTokens::addresses(''))->toBe([])
        ->and(ApiTokens::addresses(" 203.0.113.7 ;203.0.113.7\n\n2001:DB8::1 "))->toBe(['203.0.113.7', '2001:DB8::1'])
        ->and(fn () => ApiTokens::addresses('203.0.113.0/24/8'))->toThrow(ClientAreaProblem::class)
        ->and(fn () => ApiTokens::addresses(implode("\n", array_map(fn (int $last): string => "203.0.113.{$last}", range(1, 21)))))->toThrow(ClientAreaProblem::class, 'at most 20');
});
