{{-- What a check found (P70), the worst first: $result, an App\Tools\CheckResult with a report. --}}
<ul class="findings">
    @foreach ($result->report->sorted() as $finding)
        @php([$title, $more] = \App\Tools\ToolTexts::finding($finding, $result->domain))
        @php([$label, $tone] = \App\Health\HealthTexts::severity($finding->severity))
        <li>
            <span class="badge {{ $tone }}">{{ $label }}</span> {{ $title }}
            @if ($more !== null)
                <p class="fine">{{ $more }}</p>
            @endif
        </li>
    @endforeach
</ul>
