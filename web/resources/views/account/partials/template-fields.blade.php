{{--
    What a DNS template asks for (P63): the name it goes on, and what the service gave the customer. For one domain, $name is how it
    is written; for many at once (P66) it is null.
--}}
@php
    $service = ['service' => $template->serviceName];
    $bag = $errors->getBag('dnsTemplate');
    $hostError = $bag->first('host');
@endphp

@if ($bag->has('template'))
    <p class="error" role="alert">{{ $bag->first('template') }}</p>
@endif

<div class="template-form">
    <div class="field">
        <label for="template-host">{{ $template->hostRequired ? __('Name below the domain') : __('Name below the domain (optional)') }}</label>
        <input id="template-host" name="host" type="text" value="{{ old('host', $input['host']) }}" autocomplete="off" spellcheck="false" autocapitalize="off"
            aria-describedby="template-host-hint{{ $hostError ? ' template-host-error' : '' }}"
            @if ($template->hostRequired) required @endif
            @if ($hostError) aria-invalid="true" @endif>
        <p class="fine" id="template-host-hint">{{ $template->hostRequired
            ? __('Such as www or blog: :service goes on that name.', $service)
            : ($name === null
                ? __('Leave it empty for the domains themselves, or write a name below them, such as shop.')
                : __('Leave it empty for :domain itself, or write a name below it, such as shop.', ['domain' => $name])) }}</p>
        @if ($hostError)
            <p class="error" id="template-host-error">{{ $hostError }}</p>
        @endif
    </div>

    @foreach ($template->variables as $variableName => $variable)
        @php
            $id = 'template-'.$variableName;
            $error = $bag->first('values.'.$variableName);
            $help = \App\Dns\Templates\TemplateTexts::help($template, $variable);
            $value = old('values.'.$variableName, $input['values'][$variableName] ?? $variable->default ?? '');
            $long = in_array($variable->kind, ['dkim', 'spf_rules', 'verification_value', 'record_value'], true);
            $described = trim(($help || $variable->example ? $id.'-hint' : '').($error ? ' '.$id.'-error' : ''));
        @endphp
        <div class="field{{ $long ? ' wide' : '' }}">
            <label for="{{ $id }}">{{ \App\Dns\Templates\TemplateTexts::label($template, $variable) }}@if ($variable->optional) <span class="muted">({{ __('optional') }})</span>@endif</label>
            @if ($variable->options !== [])
                <select id="{{ $id }}" name="values[{{ $variableName }}]" @if ($described !== '') aria-describedby="{{ $described }}" @endif @if ($error) aria-invalid="true" @endif>
                    @foreach ($variable->options as $option)
                        <option value="{{ $option }}" @selected($value === $option)>{{ $option }}</option>
                    @endforeach
                </select>
            @elseif ($long)
                <textarea id="{{ $id }}" name="values[{{ $variableName }}]" rows="3" spellcheck="false" autocapitalize="off"
                    @if ($described !== '') aria-describedby="{{ $described }}" @endif
                    @if (! $variable->optional && $variable->default === null) required @endif
                    @if ($error) aria-invalid="true" @endif>{{ $value }}</textarea>
            @else
                <input id="{{ $id }}" name="values[{{ $variableName }}]" type="{{ $variable->kind === 'report_email' ? 'email' : 'text' }}" value="{{ $value }}" autocomplete="off" spellcheck="false" autocapitalize="off"
                    @if ($described !== '') aria-describedby="{{ $described }}" @endif
                    @if (! $variable->optional && $variable->default === null) required @endif
                    @if ($error) aria-invalid="true" @endif>
            @endif
            @if ($help || $variable->example)
                <p class="fine" id="{{ $id }}-hint">
                    {{ $help }}
                    @if ($variable->example)
                        {{ __('For example:') }} <code class="dom-name">{{ $variable->example }}</code>
                    @endif
                </p>
            @endif
            @if ($error)
                <p class="error" id="{{ $id }}-error">{{ $error }}</p>
            @endif
        </div>
    @endforeach
</div>
