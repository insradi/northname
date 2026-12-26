@extends('layouts.account')

@section('page-title', __('Team'))
@section('section', 'account')

@section('subnav')
    @include('account.partials.settings-nav', ['active' => 'team'])
@endsection

@section('page')
    <p class="intro">{{ __('Owners run everything in :account. Billing members handle renewals, credit and invoices. Technical members handle nameservers, DNSSEC and transfers.', ['account' => $account->name]) }}</p>

    @if ($errors->getBag('team')->has('member'))
        <p class="problem" role="alert">{{ $errors->getBag('team')->first('member') }}</p>
    @endif

    <section class="panel" aria-labelledby="members-heading">
        <h2 id="members-heading">{{ __('People in this account') }}</h2>
        <ul class="list">
            @foreach ($members as $member)
                @php($role = $member->pivot->role)
                <li>
                    <span>
                        <strong>{{ $member->name }}</strong>@if ($member->is(auth()->user())) {{ __('(you)') }}@endif<br>
                        <span class="muted">{{ $member->email }}</span>
                    </span>
                    <span class="actions">
                        @if ($canManage)
                            <form method="POST" action="{{ route('account.team.update', $member) }}" class="actions">
                                @csrf
                                @method('PUT')
                                <label class="visually-hidden" for="role-{{ $member->id }}">{{ __('Role of :name', ['name' => $member->name]) }}</label>
                                <select id="role-{{ $member->id }}" name="role">
                                    @foreach ($roles as $option)
                                        <option value="{{ $option->value }}" @selected($role === $option)>{{ $option->label() }}</option>
                                    @endforeach
                                </select>
                                <button type="submit" class="btn ghost small">{{ __('Save') }}<span class="visually-hidden"> {{ __('Role of :name', ['name' => $member->name]) }}</span></button>
                            </form>
                        @else
                            <x-badge :status="[$role->label(), 'muted']" />
                        @endif

                        @if ($canManage || $member->is(auth()->user()))
                            <form method="POST" action="{{ route('account.team.destroy', $member) }}">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn danger small">
                                    @if ($member->is(auth()->user()))
                                        {{ __('Leave this account') }}
                                    @else
                                        {{ __('Remove') }}<span class="visually-hidden"> {{ $member->name }}</span>
                                    @endif
                                </button>
                            </form>
                        @endif
                    </span>
                </li>
            @endforeach
        </ul>
    </section>

    @if ($canManage)
        <section class="panel" aria-labelledby="add-member-heading">
            <h2 id="add-member-heading">{{ __('Add someone') }}</h2>
            <p class="fine">{{ __('They need a :brand account of their own first. We tell them by email that you added them.') }}</p>
            <form method="POST" action="{{ route('account.team.store') }}" class="form-grid">
                @csrf
                <x-field name="email" type="email" id="member-email" :label="__('Their email address')" bag="addMember" :value="old('email')" required autocomplete="off" />
                <div class="field">
                    <label for="member-role">{{ __('Role') }}</label>
                    <select id="member-role" name="role">
                        @foreach ($roles as $option)
                            <option value="{{ $option->value }}" @selected(old('role', 'technical') === $option->value)>{{ $option->label() }}</option>
                        @endforeach
                    </select>
                </div>
                <p class="field wide"><button type="submit" class="btn">{{ __('Add to the account') }}</button></p>
            </form>
        </section>
    @endif
@endsection
