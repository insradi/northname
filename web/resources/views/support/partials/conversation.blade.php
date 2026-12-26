{{-- A support request's conversation (P58) as the customer sees it: never staff's notes. Shown as text, never as HTML. --}}
<ol class="conversation" aria-label="{{ __('Messages') }}">
    @foreach ($messages as $entry)
        @php
            $ours = $entry->kind === \App\Enums\SupportMessageKind::Staff;
            $who = $ours ? \App\Support\Brand::name() : ($entry->author?->name ?? $ticket->name);
        @endphp
        <li @class(['message', 'ours' => $ours])>
            <p class="message-head">
                <b>{{ $who }}</b>
                <time datetime="{{ $entry->created_at->toIso8601String() }}">{{ \App\Support\Localization\LocaleFormat::dateTime($entry->created_at) }}</time>
            </p>
            @if (trim($entry->body) !== '')
                <div class="message-body">{!! nl2br(e($entry->body)) !!}</div>
            @endif
            @if ($entry->attachments_dropped > 0)
                <p class="fine">{{ trans_choice('The email had :count attachment, which we did not keep.|The email had :count attachments, which we did not keep.', $entry->attachments_dropped) }}</p>
            @endif
        </li>
    @endforeach
</ol>
