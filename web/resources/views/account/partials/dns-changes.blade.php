{{--
    What a DNS template changes in a zone (P63), per name and type: the records it removes and the ones it adds. Used
    by the template page and by Domain Connect's consent page. `$plan` is an App\Dns\Templates\TemplatePlan.
--}}
@php
    $text = \App\Dns\Records\RecordText::class;
@endphp

<div class="table-wrap">
    <table class="records">
        <caption class="visually-hidden">{{ __('Changes to the zone of :domain', ['domain' => \App\Support\Localization\LocaleFormat::domain($plan->zone)]) }}</caption>
        <thead>
            <tr>
                <th scope="col">{{ __('Name') }}</th>
                <th scope="col">{{ __('Type') }}</th>
                <th scope="col">{{ __('Removed') }}</th>
                <th scope="col">{{ __('Added') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($plan->groups() as $group)
                <tr>
                    <td class="name">{{ $group['name'] }}</td>
                    <td>{{ $group['type'] }}</td>
                    <td class="value">
                        @forelse ($group['now'] as $record)
                            <span class="change">{{ $text::value($record->type, $record->content) }}</span>
                        @empty
                            <span class="muted">{{ __('nothing') }}</span>
                        @endforelse
                    </td>
                    <td class="value">
                        @forelse ($group['after'] as $record)
                            <span class="change">{{ $text::value($record->type, $record->content) }}</span>
                        @empty
                            <span class="muted">{{ __('nothing') }}</span>
                        @endforelse
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
<p class="fine">{{ __('@ is the domain itself. Records not listed stay as they are.') }}
    @if ($plan->unchanged !== [])
        {{ trans_choice(':count record the template asks for is already there.|:count records the template asks for are already there.', count($plan->unchanged), ['count' => count($plan->unchanged)]) }}
    @endif
</p>
