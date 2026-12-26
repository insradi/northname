@php
    use App\Enums\ReconciliationStatus;
    use App\Support\Localization\LocaleFormat;

    $runs = $this->runs();
    $problems = [
        'not_recorded' => 'At the gateway, not recorded here',
        'not_at_gateway' => 'Recorded here, not at the gateway',
        'amount_differs' => 'Different amount',
    ];
@endphp

<x-filament-panels::page>
    <p class="text-sm text-gray-500 dark:text-gray-400">
        Each night <code>payments:reconcile</code> asks PayPal and BTCPay what they recorded the day before and compares it
        with the payments here. Nothing is corrected automatically: a difference is for a person to look at.
    </p>

    @if ($runs->isEmpty())
        <p class="text-sm text-gray-500 dark:text-gray-400">No check has run yet.</p>
    @else
        <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900">
            <table class="w-full text-sm">
                <thead class="text-gray-500 dark:text-gray-400">
                    <tr>
                        <th class="px-4 py-3 text-left font-medium">Date</th>
                        <th class="px-4 py-3 text-left font-medium">Gateway</th>
                        <th class="px-4 py-3 text-left font-medium">Result</th>
                        <th class="px-4 py-3 text-right font-medium">At the gateway</th>
                        <th class="px-4 py-3 text-right font-medium">Recorded here</th>
                        <th class="px-4 py-3 text-left font-medium">Details</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($runs as $run)
                        <tr class="border-t border-gray-100 align-top dark:border-white/5">
                            <td class="px-4 py-3">{{ $run->for_date->toDateString() }}</td>
                            <td class="px-4 py-3">{{ $run->gateway->getLabel() }}</td>
                            <td @class([
                                'px-4 py-3',
                                'text-danger-600 dark:text-danger-400' => $run->status !== ReconciliationStatus::Balanced,
                            ])>{{ $run->status->getLabel() }}</td>
                            <td class="px-4 py-3 text-right">{{ $run->gateway_count }} · {{ LocaleFormat::money($run->gateway_cents, 'EUR', 'en') }}</td>
                            <td class="px-4 py-3 text-right">{{ $run->recorded_count }} · {{ LocaleFormat::money($run->recorded_cents, 'EUR', 'en') }}</td>
                            <td class="px-4 py-3">
                                @if ($run->message)
                                    <span class="text-danger-600 dark:text-danger-400">{{ $run->message }}</span>
                                @endif
                                @foreach ($run->differences ?? [] as $difference)
                                    <div class="font-mono text-xs">
                                        {{ $problems[$difference['problem']] ?? $difference['problem'] }}:
                                        {{ $difference['reference'] }}
                                        @if ($difference['problem'] === 'amount_differs')
                                            ({{ LocaleFormat::money((int) $difference['gateway_cents'], 'EUR', 'en') }}
                                            vs {{ LocaleFormat::money((int) $difference['recorded_cents'], 'EUR', 'en') }})
                                        @endif
                                    </div>
                                @endforeach
                                @if (! $run->message && ($run->differences ?? []) === [])
                                    <span class="text-gray-500 dark:text-gray-400">—</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-filament-panels::page>
