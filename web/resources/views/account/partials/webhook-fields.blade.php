{{-- Where a webhook goes and what it hears about (P74), for a new one and for changing one. --}}
@php
    $bag = $errors->getBag('webhook');
@endphp

<x-field name="url" :id="$id.'-url'" type="url" :label="__('Address')" bag="webhook" :value="$url" required maxlength="500" inputmode="url" autocomplete="off" spellcheck="false"
    :hint="__('On your own server, starting with https://, such as https://shop.example.com/hooks.')" />

<fieldset class="field" @if ($bag->has('events')) aria-describedby="{{ $id }}-events-error" @endif>
    <legend>{{ __('Tell it when') }}</legend>
    @foreach ($events as $event)
        <label class="choice">
            <input type="checkbox" name="events[]" value="{{ $event->value }}" @checked(in_array($event->value, $chosen, true))>
            <span>{{ $event->label() }} <code>{{ $event->value }}</code></span>
        </label>
    @endforeach
    @if ($bag->has('events'))
        <p class="error" id="{{ $id }}-events-error">{{ $bag->first('events') }}</p>
    @endif
</fieldset>
