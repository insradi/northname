@php
    use App\Support\Localization\LocaleFormat;

    $report = $this->report();
@endphp

<x-filament-panels::page>
    <div class="flex flex-wrap items-end gap-4">
        <label class="text-sm">
            <span class="mb-1 block text-gray-500 dark:text-gray-400">Year</span>
            <select wire:model.live="year" class="rounded-lg border-gray-300 text-sm dark:border-white/20 dark:bg-gray-900">
                @foreach ($this->years() as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
        </label>

        <label class="text-sm">
            <span class="mb-1 block text-gray-500 dark:text-gray-400">Quarter</span>
            <select wire:model.live="quarter" class="rounded-lg border-gray-300 text-sm dark:border-white/20 dark:bg-gray-900">
                @foreach ([1, 2, 3, 4] as $value)
                    <option value="{{ $value }}">Q{{ $value }}</option>
                @endforeach
            </select>
        </label>

        <x-filament::button wire:click="download" icon="heroicon-o-arrow-down-tray" color="gray">
            CSV
        </x-filament::button>
    </div>

    <p class="text-sm text-gray-500 dark:text-gray-400">
        Sales declared through the One Stop Shop between {{ $report['from'] }} and {{ $report['to'] }}.
        Credit notes are subtracted in the quarter they were issued in. Nothing is filed automatically.
    </p>

    @if ($report['rows'] === [])
        <p class="text-sm text-gray-500 dark:text-gray-400">No OSS sales in this quarter.</p>
    @else
        <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900">
            <table class="w-full text-sm">
                <thead class="text-gray-500 dark:text-gray-400">
                    <tr>
                        <th class="px-4 py-3 text-left font-medium">Country</th>
                        <th class="px-4 py-3 text-right font-medium">Rate</th>
                        <th class="px-4 py-3 text-right font-medium">Net</th>
                        <th class="px-4 py-3 text-right font-medium">VAT</th>
                        <th class="px-4 py-3 text-right font-medium">Invoices</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report['rows'] as $row)
                        <tr class="border-t border-gray-100 dark:border-white/5">
                            <td class="px-4 py-3 font-medium">{{ $row['country'] }}</td>
                            <td class="px-4 py-3 text-right">{{ number_format($row['rate_bp'] / 100, 1) }} %</td>
                            <td class="px-4 py-3 text-right">{{ LocaleFormat::money($row['net_cents']) }}</td>
                            <td class="px-4 py-3 text-right">{{ LocaleFormat::money($row['vat_cents']) }}</td>
                            <td class="px-4 py-3 text-right">{{ $row['invoices'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="border-t border-gray-300 font-medium dark:border-white/20">
                        <td class="px-4 py-3">Total</td>
                        <td></td>
                        <td class="px-4 py-3 text-right">{{ LocaleFormat::money($report['totals']['net_cents']) }}</td>
                        <td class="px-4 py-3 text-right">{{ LocaleFormat::money($report['totals']['vat_cents']) }}</td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    @endif
</x-filament-panels::page>
