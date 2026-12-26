{{--
    Asking us to start at once and accepting that the right of withdrawal ends when the work is done (P50,
    App\Checkout\Agreements::START_NOW), for a renewal or a restore. Checkout has the same among its terms.
--}}
<div class="field">
    <label class="choice" for="{{ $id }}">
        <input type="checkbox" id="{{ $id }}" name="start_now" value="1" required @checked(old('start_now'))>
        <span>{{ $sentence }}</span>
    </label>
    <p class="fine">
        <a href="{{ route('legal.refunds', ['locale' => app()->getLocale()]) }}#withdrawal" target="_blank" rel="noopener">{{ __('Right of withdrawal') }}</a>
        · <a href="{{ route('legal.terms', ['locale' => app()->getLocale()]) }}" target="_blank" rel="noopener">{{ __('The terms that apply') }}</a>
    </p>
</div>
