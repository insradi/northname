{{-- The cookies the site sets (P50), from App\Legal\CookieList. --}}
<div class="retention">
    <div class="table-wrap">
        <table>
            <caption class="visually-hidden">{{ __('Each cookie, what it is for, and how long it stays') }}</caption>
            <thead>
                <tr>
                    <th scope="col">{{ __('Name') }}</th>
                    <th scope="col">{{ __('What it is for') }}</th>
                    <th scope="col">{{ __('How long it stays') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach (\App\Legal\CookieList::all() as $cookie)
                    <tr>
                        <th scope="row"><code>{{ $cookie['name'] }}</code></th>
                        <td>{{ $cookie['purpose'] }}</td>
                        <td>{{ $cookie['kept'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
