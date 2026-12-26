{{-- The pages under "Account" (P40). Bringing others is there only while there is something to get for it (P71). --}}
<nav class="subnav" aria-label="{{ __('Account settings') }}">
    @foreach (array_filter([
        'overview' => [route('account'), __('Overview')],
        'profile' => [route('account.profile'), __('Profile')],
        'security' => [route('account.security'), __('Security')],
        'team' => [route('account.team'), __('Team')],
        'billing' => [route('account.billing'), __('Billing details')],
        'holders' => [route('account.holders'), __('Holder details')],
        'invite' => app(\App\Invitations\Invitations::class)->offered() ? [route('account.invite'), __('Invite others')] : null,
        'api' => [route('account.api'), __('API')],
        'privacy' => [route('account.privacy'), __('Your data')],
    ]) as $key => [$href, $label])
        <a href="{{ $href }}" @if ($key === $active) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
