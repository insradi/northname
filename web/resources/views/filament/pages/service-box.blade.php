@php
    $status = $this->status();
    $names = $this->names();
    $rows = $status === null ? [] : [
        ['Last call', $status->last_seen_at?->utc()->format('Y-m-d H:i').' UTC', $status->isOnline()],
        ['Configuration', $status->isCurrent() ? 'Up to date ('.$status->applied_version.')' : 'On its way: runs '.($status->applied_version ?? 'none').', offered '.$status->wanted_version, $status->isCurrent() && $status->error === null],
        ['In place since', $status->applied_at === null ? '—' : $status->applied_at->utc()->format('Y-m-d H:i').' UTC', true],
        ['Mail waiting to leave', (string) ($status->mail_queue ?? '—'), true],
        ['Of that, for over an hour', ($status->mail_late ?? '—').($status->mail_late_reason === null ? '' : ': '.$status->mail_late_reason), ($status->mail_late ?? 0) === 0],
        ['Free disk', $status->disk_free_percent === null ? '—' : $status->disk_free_percent.' %', ($status->disk_free_percent ?? 100) >= config('northname.monitoring.disk_warning_percent')],
        ['Agent', $status->agent_version ?? '—', true],
    ];
@endphp

<x-filament-panels::page>
    <p class="text-sm text-gray-500 dark:text-gray-400">
        A small server of its own for web forwarding, parked pages and incoming mail. It calls every half minute, fetches
        its configuration by itself and says here how it is doing. Its names: {{ implode(', ', $names) }}.
    </p>

    @if ($status === null)
        <x-filament::section heading="It has never called">
            <p class="text-sm">
                Install it with <code>northname add box</code>. If it is installed already, look at the
                tunnel (<code>wg show wg-nn-box</code> on both sides) and at <code>journalctl -u northname-box</code> on the box.
            </p>
        </x-filament::section>
    @else
        @if ($status->error !== null)
            <x-filament::section heading="The new configuration doesn’t work, so the old one stays">
                <p class="text-sm text-danger-600 dark:text-danger-400">{{ $status->error }}</p>
            </x-filament::section>
        @endif

        <x-filament::section heading="Status">
            <dl class="grid gap-x-8 gap-y-2 text-sm sm:grid-cols-2">
                @foreach ($rows as [$label, $value, $good])
                    <div class="flex justify-between gap-4 border-b border-gray-100 py-1 dark:border-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                        <dd @class(['font-medium', 'text-danger-600 dark:text-danger-400' => ! $good])>{{ $value }}</dd>
                    </div>
                @endforeach
                @foreach ($status->services ?? [] as $service => $runs)
                    <div class="flex justify-between gap-4 border-b border-gray-100 py-1 dark:border-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ $service }}</dt>
                        <dd @class(['font-medium', 'text-danger-600 dark:text-danger-400' => ! $runs])>{{ $runs ? 'running' : 'not running' }}</dd>
                    </div>
                @endforeach
            </dl>
        </x-filament::section>

        <x-filament::section heading="Certificates" :description="'Asked for from Let’s Encrypt as soon as a name points at the box, and renewed 30 days before they end. '.($status->certificates_wanted === null ? '' : $status->certificates_working.' of '.$status->certificates_wanted.' names have one. Listed are the box’s own names, and customers’ names with a problem or on their way.')">
            @if (($status->certificates ?? []) === [])
                <p class="text-sm text-gray-500 dark:text-gray-400">None yet.</p>
            @else
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-start text-gray-500 dark:text-gray-400">
                            <th scope="col" class="py-1 text-start font-medium">Name</th>
                            <th scope="col" class="py-1 text-start font-medium">State</th>
                            <th scope="col" class="py-1 text-start font-medium">Until</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($status->certificates as $certificate)
                            <tr class="border-t border-gray-100 dark:border-white/5">
                                <td class="py-1 font-mono">{{ $certificate['host'] }}</td>
                                <td @class(['py-1', 'text-danger-600 dark:text-danger-400' => $certificate['state'] === 'failed'])>
                                    {{ ['ok' => 'Works', 'waiting' => 'Waiting', 'failed' => 'Failed'][$certificate['state']] ?? $certificate['state'] }}@if (! empty($certificate['error'])): {{ $certificate['error'] }}@endif
                                </td>
                                <td class="py-1">{{ isset($certificate['expires_at']) ? substr($certificate['expires_at'], 0, 10) : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
