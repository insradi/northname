{{--
    One text field of a plain form (sign-in pages and the client area, P40), in the storefront's style. Its error comes
    from the named error bag, so several forms on one page each show their own.
--}}
@props(['name', 'label', 'type' => 'text', 'id' => null, 'hint' => null, 'bag' => 'default', 'wide' => false])

@php
    $id ??= $name;
    $message = $errors->getBag($bag)->first($name);
    $describedBy = trim(($hint ? $id.'-hint' : '').' '.($message ? $id.'-error' : ''));
@endphp

<div @class(['field', 'wide' => $wide])>
    <label for="{{ $id }}">{{ $label }}</label>
    <input id="{{ $id }}" name="{{ $name }}" type="{{ $type }}"
        @if ($message) aria-invalid="true" @endif
        @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
        {{ $attributes }}>
    @if ($hint)
        <p class="fine" id="{{ $id }}-hint">{{ $hint }}</p>
    @endif
    @if ($message)
        <p class="error" id="{{ $id }}-error">{{ $message }}</p>
    @endif
</div>
