{{-- Writing again in a support request (P58): the client area posts to its own route, a guest to the signed link. --}}
@php
    $replyError = $errors->getBag($bag)->first('message');
@endphp

<section class="panel" aria-labelledby="reply-heading">
    <h2 id="reply-heading">{{ $closed ? __('Write again') : __('Your reply') }}</h2>
    @if ($closed)
        <p>{{ __('This request is closed. Writing in it opens it again.') }}</p>
    @endif
    <form method="POST" action="{{ $action }}" class="stack">
        @csrf
        <div class="field">
            <label for="reply-message">{{ __('Message') }}</label>
            <textarea id="reply-message" name="message" rows="7" required maxlength="{{ config('northname.support.max_message_length') }}" class="prose"
                aria-describedby="reply-hint{{ $replyError ? ' reply-error' : '' }}"
                @if ($replyError) aria-invalid="true" @endif>{{ old('message') }}</textarea>
            <p class="fine" id="reply-hint">{{ __('Text only: no attachments. Never send passwords or card numbers.') }}</p>
            @if ($replyError)
                <p class="error" id="reply-error">{{ $replyError }}</p>
            @endif
        </div>
        <p><button type="submit" class="btn">{{ __('Send') }}</button></p>
    </form>
</section>
