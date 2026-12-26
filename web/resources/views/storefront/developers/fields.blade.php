{{-- A table of fields (App\Api\Spec\FieldList). `optional` says which can be left out: in an answer nothing is. `pages` are the
     pages that describe shapes this one doesn't. --}}
<div class="table-wrap" tabindex="0" role="group" aria-label="{{ $caption }}">
    <table class="fields rows" role="table">
        <caption class="visually-hidden">{{ $caption }}</caption>
        <thead role="rowgroup">
            <tr role="row">
                <th scope="col" role="columnheader">{{ $caption }}</th>
                <th scope="col" role="columnheader">What it is</th>
            </tr>
        </thead>
        <tbody role="rowgroup">
            @foreach ($rows as $row)
                <tr role="row">
                    <th scope="row" role="rowheader"><code>{{ $row['name'] }}</code>
                        <small>@if ($row['shape'] !== null)<a href="{{ $pages[$row['shape']] ?? '' }}#{{ \App\Api\Spec\DocText::anchor($row['shape']) }}">{{ $row['type'] }}</a>@else{{ $row['type'] }}@endif{{ $optional && ! $row['needed'] ? ', can be left out' : '' }}</small>
                    </th>
                    <td role="cell">{{ \App\Api\Spec\DocText::html($row['about']) }}
                        @if ($row['values'] !== [])
                            <span class="values">{{ implode(', ', $row['values']) }}</span>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
