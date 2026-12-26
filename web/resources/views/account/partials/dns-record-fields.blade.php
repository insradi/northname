{{--
    The fields of one DNS record (P41): name, type, TTL and value. Used by the add form on the DNS page and by the
    edit page; `$bag` is the form's error bag, `$prefix` keeps the ids apart, `$record` is the record being changed.
--}}
@php
    $bagErrors = $errors->getBag($bag);
    $nameError = $bagErrors->first('name');
    $valueError = $bagErrors->first('value') ?: $bagErrors->first('type') ?: $bagErrors->first('ttl');
    $zoneName = \App\Support\Localization\LocaleFormat::domain($zone->name);
    $currentName = old('name', $record?->name ?? '');
    $currentType = old('type', $record?->type->value ?? 'A');
    $currentTtl = (int) old('ttl', $record?->ttl ?? config('northname.dns.default_ttl'));
    $currentValue = old('value', $record ? \App\Dns\Records\RecordText::value($record->type, $record->content) : '');
@endphp

<div class="record-form">
    <div class="field">
        <label for="{{ $prefix }}-name">{{ __('Name') }}</label>
        <input id="{{ $prefix }}-name" name="name" type="text" value="{{ $currentName }}" autocomplete="off" spellcheck="false" autocapitalize="off"
            aria-describedby="{{ $prefix }}-name-hint{{ $nameError ? ' '.$prefix.'-name-error' : '' }}"
            @if ($nameError) aria-invalid="true" @endif>
        <p class="fine" id="{{ $prefix }}-name-hint">{{ __('@ is :zone itself. A name below it is written without the domain, such as www.', ['zone' => $zoneName]) }}</p>
        @if ($nameError)
            <p class="error" id="{{ $prefix }}-name-error">{{ $nameError }}</p>
        @endif
    </div>

    <div class="field">
        <label for="{{ $prefix }}-type">{{ __('Type') }}</label>
        <select id="{{ $prefix }}-type" name="type">
            @foreach ($types as $type)
                <option value="{{ $type->value }}" @selected($currentType === $type->value)>{{ $type->value }}</option>
            @endforeach
        </select>
    </div>

    <div class="field">
        <label for="{{ $prefix }}-ttl">{{ __('TTL') }}</label>
        <select id="{{ $prefix }}-ttl" name="ttl" aria-describedby="{{ $prefix }}-ttl-hint">
            @foreach ($ttls as $ttl)
                <option value="{{ $ttl }}" @selected($currentTtl === $ttl)>{{ \App\Dns\Records\RecordText::ttl($ttl) }}</option>
            @endforeach
        </select>
        <p class="fine" id="{{ $prefix }}-ttl-hint">{{ __('How long other servers may keep the answer.') }}</p>
    </div>

    <div class="field value">
        <label for="{{ $prefix }}-value">{{ __('Value') }}</label>
        <textarea id="{{ $prefix }}-value" name="value" rows="2" spellcheck="false" autocapitalize="off"
            aria-describedby="{{ $prefix }}-value-hint{{ $valueError ? ' '.$prefix.'-value-error' : '' }}"
            @if ($valueError) aria-invalid="true" @endif>{{ $currentValue }}</textarea>
        <p class="fine" id="{{ $prefix }}-value-hint">{{ __('Host names are written in full, such as mail.:zone. Each type’s value is shown in the examples.', ['zone' => $zoneName]) }}</p>
        @if ($valueError)
            <p class="error" id="{{ $prefix }}-value-error">{{ $valueError }}</p>
        @endif
    </div>
</div>
