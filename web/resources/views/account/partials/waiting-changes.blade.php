{{-- Changes held by the account's change delay (P49), with a cancel button for owners and whoever asked. --}}
<section class="panel" aria-labelledby="owners-waiting-heading">
    <h2 id="owners-waiting-heading">{{ __('Waiting for the owners') }}</h2>

    @if ($errors->getBag('delayedChanges')->has('change'))
        <p class="error">{{ $errors->getBag('delayedChanges')->first('change') }}</p>
    @endif

    <ul class="list">
        @foreach ($changes as $change)
            <li>
                <span>
                    {{ \App\Security\ChangeDelay::describe($change) }}<br>
                    <span class="muted">{{ __('Goes ahead on :date unless an owner cancels it.', ['date' => \App\Support\Localization\LocaleFormat::dateTime($change->effective_at)]) }}</span>
                </span>
                @if ($isOwner || (int) $change->requested_by === auth()->id())
                    <form method="POST" action="{{ route('account.changes.cancel', $change) }}">
                        @csrf
                        <button type="submit" class="btn danger small">{{ __('Cancel') }}<span class="visually-hidden"> {{ \App\Security\ChangeDelay::describe($change) }}</span></button>
                    </form>
                @endif
            </li>
        @endforeach
    </ul>
</section>
