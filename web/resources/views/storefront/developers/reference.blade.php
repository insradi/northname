{{-- The calls of one group, and what they answer with. English only: it is the API's own description. --}}
@php
    $examples = \App\Api\Spec\Examples::class;
    $fields = \App\Api\Spec\FieldList::class;
    $text = \App\Api\Spec\DocText::class;
    $first = array_key_first($shapes);
@endphp

@if (count($endpoints) > 1)
    <nav class="contents" aria-label="Calls on this page">
        <ul>
            @foreach ($endpoints as $endpoint)
                <li><a href="#{{ $endpoint->id }}">{{ $endpoint->summary }}</a></li>
            @endforeach
        </ul>
    </nav>
@endif

@foreach ($endpoints as $endpoint)
    <section class="call" aria-labelledby="{{ $endpoint->id }}">
        <h2 id="{{ $endpoint->id }}">{{ $endpoint->summary }}</h2>
        <p class="address"><b>{{ $endpoint->method }}</b> {{ $endpoint->uri }}</p>

        @if ($endpoint->about !== '')
            <p>{{ $text::html($endpoint->about) }}</p>
        @endif

        <p class="fine">
            @if ($endpoint->scopes === [])
                Any token.
            @else
                Scope:
                @foreach ($endpoint->scopes as $scope)
                    <code>{{ $scope->value }}</code>{{ $loop->last ? '.' : ' or' }}
                @endforeach
            @endif
            @if ($endpoint->buys)
                Needs an <a href="{{ route('developers.section', ['section' => 'basics']) }}#idempotency">Idempotency-Key</a>.
            @endif
            @if ($endpoint->budget !== null)
                At most {{ \App\Http\Middleware\Api\LimitApiCalls::budget($endpoint->budget) }} a minute.
            @endif
        </p>

        @php
            $parameters = [];

            foreach ($endpoint->path as $name => $schema) {
                $parameters[] = $fields::row('{'.$name.'}', $schema, true);
            }

            foreach ($endpoint->query as $name => $schema) {
                $parameters[] = $fields::row('?'.$name, $schema, in_array($name, $endpoint->needs, true));
            }
        @endphp

        @if ($parameters !== [])
            @include('storefront.developers.fields', ['caption' => 'In the address', 'rows' => $parameters, 'optional' => true])
        @endif

        @if ($endpoint->body !== null)
            @include('storefront.developers.fields', ['caption' => 'In the body', 'rows' => $fields::of($endpoint->body), 'optional' => true])
        @endif

        <p class="label">curl</p>
        <pre tabindex="0"><code>{{ $examples::curl($endpoint) }}</code></pre>
        <p class="label">PHP</p>
        <pre tabindex="0"><code>{{ $examples::php($endpoint) }}</code></pre>

        <p>
            Answers with
            @foreach ($endpoint->answers as $status => $shape)
                @if ($shape === null)
                    {{ $status }} and the PDF.
                @else
                    {{ $status }} and {{ str_ends_with($shape, '[]') ? 'a list of ' : '' }}<a href="#{{ $text::anchor($shape) }}">{{ rtrim($shape, '[]') }}</a>{{ $loop->last ? '.' : ', or' }}
                @endif
            @endforeach
        </p>

        @if ($endpoint->refuses !== [])
            <p>
                It can refuse with
                @foreach ($endpoint->refuses as $code)
                    <a href="{{ route('developers.section', ['section' => 'basics']) }}#{{ $code->value }}"><code>{{ $code->value }}</code></a>{{ $loop->last ? '.' : ',' }}
                @endforeach
            </p>
        @endif
    </section>
@endforeach

@if ($first !== null)
    <h2 id="answers">What comes back</h2>
    <p>Everything is under <code>data</code>. A field without a value is <code>null</code>, never missing. We may add fields, so ignore those you don’t know.</p>

    @foreach ($shapes as $name => $shape)
        <h3 id="{{ $text::anchor($name) }}">{{ $name }}</h3>
        <p>{{ $text::html($shape['description'] ?? '') }}</p>
        @include('storefront.developers.fields', ['caption' => $name, 'rows' => $fields::of($shape), 'optional' => false])
    @endforeach

    <h3 id="example">An example: {{ $first }}</h3>
    <pre tabindex="0"><code>{{ $examples::json(\App\Api\Spec\Shape::thing('', ['data' => \App\Api\Spec\Shape::named($first)])) }}</code></pre>
@endif
