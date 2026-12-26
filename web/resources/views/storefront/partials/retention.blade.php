{{--
    How long each kind of personal data is kept (P57), under the heading the privacy policy gives it (P50). Drawn from
    the rules `retention:apply` enforces every night (App\Privacy\RetentionRules), so the policy can't say something the
    app doesn't do.
--}}
<div class="retention">
    <p>{{ __('We remove or anonymise each kind of data when its time is up, every night.') }}</p>
    <div class="table-wrap">
        <table>
            <caption class="visually-hidden">{{ __('How long we keep each kind of data, and why') }}</caption>
            <thead>
                <tr>
                    <th scope="col">{{ __('What') }}</th>
                    <th scope="col">{{ __('How long') }}</th>
                    <th scope="col">{{ __('Why') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach (\App\Privacy\RetentionRules::shown() as $rule)
                    <tr>
                        <th scope="row">{{ $rule->data() }}</th>
                        <td>{{ $rule->period() }}</td>
                        <td>{{ $rule->reason() }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
