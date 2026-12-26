{{-- To somebody else's account here, or another of one's own. --}}
<section class="panel" aria-labelledby="chosen-heading">
    <h2 id="chosen-heading">{{ __('The domains') }}</h2>
    @include('account.bulk.names')
    @if ($obstacles !== [])
        <p class="warning">{{ __('Some can’t go right now. Choose again without them, or see to it first:') }}</p>
        <ul class="blockers">
            @foreach ($obstacles as $obstacle)
                <li>{{ $obstacle }}</li>
            @endforeach
        </ul>
    @endif
</section>

@if ($obstacles === [])
    <section class="panel" aria-labelledby="offer-heading">
        <h2 id="offer-heading">{{ __('Offer them to somebody') }}</h2>
        <ul class="points">
            <li>{{ __('We email them the offer. They sign in with that address, and choose which of their accounts takes the domains. It costs neither of you anything.') }}</li>
            <li>{{ __('The DNS records and web forwarding go along, so websites and email keep working.') }}</li>
            <li>{{ __('The holder stays the same, unless they name another one. They see the holder’s name, address, email and phone number.') }}</li>
            <li>{{ __('Afterwards the domains are theirs to look after. Only they can give them back.') }}</li>
        </ul>
        <form method="POST" action="{{ route('account.bulk.start', $run) }}" class="stack">
            @csrf
            <x-field name="email" type="email" id="move-email" :label="__('Their email address')" bag="bulk" :value="old('email')" required maxlength="255" autocomplete="off" autocapitalize="off" />
            @if ($hasMail)
                <input type="hidden" name="asked_mail" value="1">
                <label class="choice" for="move-mail">
                    <input type="checkbox" id="move-mail" name="with_mail" value="1" @checked(old('asked_mail') === null || old('with_mail'))>
                    <span>{{ __('Their forwarded email addresses go along. The new account then sees which mailboxes they go to. Without this, email to those addresses is refused once the domains have moved.') }}</span>
                </label>
            @endif
            <x-field name="password" type="password" id="move-password" :label="__('Your password')" bag="bulk" required autocomplete="current-password" />
            @if (auth()->user()->hasEnabledTwoFactorAuthentication())
                <x-field name="code" id="move-code" :label="__('Authenticator code')" bag="bulk" inputmode="numeric" required autocomplete="one-time-code" />
            @endif
            <p><button type="submit" class="btn">{{ __('Send the offer') }}</button></p>
        </form>
    </section>
@endif
