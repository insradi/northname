<?php

use App\Enums\AccountRole;
use App\Enums\CustomerNoticeAudience;
use App\Enums\CustomerNoticeKind;
use App\Enums\CustomerNoticeStatus;
use App\Enums\MailStatus;
use App\Enums\StaffRole;
use App\Filament\Resources\CustomerNotices\CustomerNoticeResource;
use App\Filament\Resources\CustomerNotices\Pages\CreateCustomerNotice;
use App\Filament\Resources\CustomerNotices\Pages\EditCustomerNotice;
use App\Filament\Resources\CustomerNotices\Pages\ListCustomerNotices;
use App\Filament\Resources\CustomerNotices\Pages\ViewCustomerNotice;
use App\Filament\Resources\CustomerNotices\RelationManagers\DeliveriesRelationManager;
use App\Jobs\SendCustomerNotices;
use App\Mail\DeliveryRules;
use App\Models\Account;
use App\Models\Contact;
use App\Models\CustomerNotice;
use App\Models\Domain;
use App\Models\MailLog;
use App\Models\Tld;
use App\Models\User;
use App\Node\Sleeper;
use App\Notices\NoticeCopy;
use App\Notices\NoticeSender;
use App\Notifications\CustomerNoticeEmail;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\TravellingSleeper;

/*
 * P56: writing, checking and sending a notice in Admin → Support → Notices.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-04 09:00:00', 'UTC'));
    app()->instance(Sleeper::class, new TravellingSleeper);
    Queue::fake([SendCustomerNotices::class]);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    storefrontCatalogue();

    $this->customer = User::factory()->create(['name' => 'Anna Asiakas', 'email' => 'anna@example.org']);
    $this->account = Account::factory()->create(['name' => 'Anna Oy']);
    $this->account->users()->attach($this->customer->id, ['role' => AccountRole::Owner->value]);
    Domain::factory()->for($this->account)->for(Tld::query()->where('name', 'com')->sole())->create(['name' => 'anna.com', 'unicode_name' => 'anna.com']);
    $this->owner = User::factory()->staff()->withAppAuthentication()->create(['name' => 'Olli Omistaja', 'email' => 'olli@example.org']);
    $this->actingAs($this->owner);
});

function noticeCode(User $staff): string
{
    return app(Google2FA::class)->getCurrentOtp((string) $staff->getAppAuthenticationSecret());
}

it('takes a notice from the usual text to everybody’s mailbox', function () {
    $create = Livewire::test(CreateCustomerNotice::class)
        ->fillForm(['kind' => CustomerNoticeKind::Closing->value, 'takes_effect_on' => '2027-02-15', 'audience' => CustomerNoticeAudience::Everybody->value])
        // Holders outside the account hear of a shop that closes, unless staff say otherwise.
        ->assertSchemaStateSet(['tell_holders' => true])
        ->callAction(TestAction::make('useUsualText')->schemaComponent('kind'));

    expect($create->get('data.texts.fi.subject'))->toBe(':brand lopettaa toimintansa :date')
        ->and($create->get('data.texts.sv.body'))->toContain('Du behåller dina domäner');

    $create->call('create')->assertHasNoFormErrors();
    $notice = CustomerNotice::query()->sole();
    $create->assertRedirect(CustomerNoticeResource::getUrl('view', ['record' => $notice]));

    expect($notice->written_by)->toBe($this->owner->id)->and($notice->tell_holders)->toBeTrue()->and($notice->registries)->toBeNull();

    // The page says what is missing, and nothing leaves before that is done.
    $view = Livewire::test(ViewCustomerNotice::class, ['record' => $notice->id])
        ->assertSee('Before it can be sent')
        ->assertSee('Still to be filled in, or taken out, in English')
        ->assertActionDisabled('sendNotice')
        ->assertActionVisible('sendNoticeToMe')
        ->assertActionHidden('stopNotice');
    expect($view->instance()->getRelationManagers())->toBe([]);

    $texts = array_map(fn (array $text): array => ['subject' => $text['subject'], 'body' => (string) preg_replace('/\{\{.*?\}\}/su', 'x', $text['body'])], $notice->texts);
    Livewire::test(EditCustomerNotice::class, ['record' => $notice->id])->fillForm(['texts' => $texts])->call('save')->assertHasNoFormErrors();

    // A copy for whoever wrote it, also where email to customers is held back.
    app()->instance('env', 'staging');
    Livewire::test(ViewCustomerNotice::class, ['record' => $notice->id])
        ->assertDontSee('Before it can be sent')
        ->assertSee('closes down on 15 February 2027')
        ->callAction('sendNoticeToMe', ['languages' => ['en', 'fi']])
        ->assertNotified('Sent to you.');
    expect(MailLog::query()->where('notification', NoticeCopy::class)->pluck('recipient')->unique()->all())->toBe(['olli@example.org'])
        ->and(MailLog::query()->where('notification', NoticeCopy::class)->where('locale', 'fi')->sole()->subject)->toStartWith('[Copy for you] ')
        ->and(app(DeliveryRules::class)->allows(['anna@example.org'], CustomerNoticeEmail::class))->toBeFalse();
    app()->instance('env', 'testing');

    // A wrong code sends nothing.
    Livewire::test(ViewCustomerNotice::class, ['record' => $notice->id])
        ->callAction('sendNotice', ['code' => '000000'])
        ->assertNotified('That code is not valid. Nothing was sent.');
    expect($notice->refresh()->isDraft())->toBeTrue();

    Livewire::test(ViewCustomerNotice::class, ['record' => $notice->id])
        ->callAction('sendNotice', ['code' => noticeCode($this->owner)])
        ->assertHasNoActionErrors()
        ->assertNotified('On its way. You hear here when everybody has it.');
    Queue::assertPushed(SendCustomerNotices::class);
    app(NoticeSender::class)->run();

    expect($notice->refresh()->status)->toBe(CustomerNoticeStatus::Sent)->and($notice->sent_by)->toBe($this->owner->id);
    $this->get(CustomerNoticeResource::getUrl('view', ['record' => $notice]))->assertOk()->assertSeeInOrder(['Who has it', 'Accounts told', 'Audit trail', 'notice.sent']);

    // Sent is sent.
    $this->get(CustomerNoticeResource::getUrl('edit', ['record' => $notice]))->assertForbidden();
    Livewire::test(ViewCustomerNotice::class, ['record' => $notice->id])->assertActionHidden('sendNotice')->assertActionHidden('edit')->assertActionVisible('stopNotice');
});

it('asks once more before something leaves later than promised', function () {
    $notice = CustomerNotice::create([
        'kind' => CustomerNoticeKind::Terms, 'audience' => CustomerNoticeAudience::Everybody, 'takes_effect_on' => '2027-01-20',
        'texts' => array_fill_keys(['en', 'fi', 'sv'], ['subject' => 'x :date', 'body' => 'y']),
    ]);

    Livewire::test(ViewCustomerNotice::class, ['record' => $notice->id])
        ->assertSee('at least 30 days before, as our terms promise. From today it is 16.')
        ->callAction('sendNotice', ['code' => noticeCode($this->owner)])
        ->assertNotified('It is later than promised. Nothing was sent.');
    expect($notice->refresh()->isDraft())->toBeTrue();

    // The code wasn't used up by that.
    Livewire::test(ViewCustomerNotice::class, ['record' => $notice->id])->callAction('sendNotice', ['code' => noticeCode($this->owner), 'late' => true]);
    expect($notice->refresh()->status)->toBe(CustomerNoticeStatus::Sending);
});

it('shows which accounts it didn’t reach, with a number to call', function () {
    Contact::factory()->for($this->account)->create(['phone' => '+358401234567', 'is_default' => true]);
    $silent = Account::factory()->create(['name' => 'Hiljainen Oy']);
    Domain::factory()->for($silent)->for(Tld::query()->where('name', 'com')->sole())->create(['name' => 'hiljainen.com', 'unicode_name' => 'hiljainen.com']);
    Contact::factory()->for($silent)->create(['phone' => '+358409876543']);
    $fine = User::factory()->create(['email' => 'bert@example.org']);
    $other = Account::factory()->create(['name' => 'Bert Oy']);
    $other->users()->attach($fine->id, ['role' => AccountRole::Owner->value]);

    $notice = CustomerNotice::create([
        'kind' => CustomerNoticeKind::Incident, 'audience' => CustomerNoticeAudience::Everybody,
        'texts' => array_fill_keys(['en', 'fi', 'sv'], ['subject' => 'An incident', 'body' => 'It is over.']),
    ]);
    app(NoticeSender::class)->send($notice, $this->owner);
    app(NoticeSender::class)->run();
    MailLog::query()->where('recipient', 'anna@example.org')->update(['status' => MailStatus::Bounced->value]);
    [$bounced, $arrived] = [$notice->deliveries()->where('email', 'anna@example.org')->sole(), $notice->deliveries()->where('email', 'bert@example.org')->sole()];

    $this->get(CustomerNoticeResource::getUrl('view', ['record' => $notice]))->assertOk()->assertSee('Hiljainen Oy')->assertSee('+358409876543');
    Livewire::test(DeliveriesRelationManager::class, ['ownerRecord' => $notice, 'pageClass' => ViewCustomerNotice::class])
        ->assertCanSeeTableRecords([$bounced, $arrived])
        ->assertTableColumnStateSet('trouble', 'The email came back', $bounced)
        ->assertTableColumnStateSet('phone', '+358401234567', $bounced)
        ->filterTable('trouble')
        ->assertCanSeeTableRecords([$bounced])
        ->assertCanNotSeeTableRecords([$arrived]);
});

it('tidies what staff typed, and keeps only what goes with the audience', function () {
    Livewire::test(CreateCustomerNotice::class)
        ->fillForm([
            'kind' => CustomerNoticeKind::Incident->value, 'audience' => CustomerNoticeAudience::Listed->value, 'domains' => "Anna.com, anna.com\r\nääkkönen.fi",
            'texts' => ['en' => ['subject' => ' An incident ', 'body' => "One\r\nTwo"]],
        ])
        ->call('create')->assertHasNoFormErrors();

    $notice = CustomerNotice::query()->sole();
    expect($notice->domains)->toBe(['anna.com', 'xn--kknen-fraa0m.fi'])
        ->and($notice->texts['en'])->toBe(['subject' => 'An incident', 'body' => "One\nTwo"])
        ->and($notice->texts['sv'])->toBe(['subject' => '', 'body' => ''])
        ->and(CustomerNoticeResource::audienceText($notice))->toBe('The accounts of anna.com, xn--kknen-fraa0m.fi');

    // The domains come back one on each line.
    expect(Livewire::test(EditCustomerNotice::class, ['record' => $notice->id])->get('data.domains'))->toBe("anna.com\nxn--kknen-fraa0m.fi");
    Livewire::test(EditCustomerNotice::class, ['record' => $notice->id])->fillForm(['audience' => CustomerNoticeAudience::Site->value, 'shown_until' => '2027-01-05 09:00'])->call('save')->assertHasNoFormErrors();
    expect($notice->refresh()->domains)->toBeNull()->and($notice->shown_until?->toDateTimeString())->toBe('2027-01-05 09:00:00');

    // Off the site again, once it is there.
    $notice->update(['texts' => array_fill_keys(['en', 'fi', 'sv'], ['subject' => 'An incident', 'body' => 'x'])]);
    app(NoticeSender::class)->send($notice, $this->owner);
    Livewire::test(ViewCustomerNotice::class, ['record' => $notice->id])->callAction('showNoticeOnSite', ['until' => null])->assertNotified('It isn’t on the site any more.');
    expect($notice->refresh()->isOnSite())->toBeFalse();
});

it('is for owners to write and for everybody on the staff to read', function () {
    $notice = CustomerNotice::create(['kind' => CustomerNoticeKind::Other, 'audience' => CustomerNoticeAudience::Everybody, 'texts' => ['en' => ['subject' => 'Something', 'body' => 'x']]]);

    foreach ([StaffRole::Support, StaffRole::Finance, StaffRole::ReadOnly] as $role) {
        $this->actingAs(User::factory()->staff($role)->withAppAuthentication()->create());
        Livewire::test(ListCustomerNotices::class)->assertCanSeeTableRecords([$notice])->assertActionHidden('create');
        Livewire::test(ViewCustomerNotice::class, ['record' => $notice->id])->assertSee('Something')->assertActionHidden('sendNotice')->assertActionHidden('sendNoticeToMe')->assertActionHidden('edit');
        $this->get(CustomerNoticeResource::getUrl('create'))->assertForbidden();
    }
});
