@php
    $statusBadge = fn (string $status): array => match ($status) {
        'late' => ['danger', 'Late'],
        'empty' => ['gray', 'No data'],
        default => ['success', 'OK'],
    };
    $cell = 'padding:.4rem .6rem;border-bottom:1px solid rgba(127,127,127,.2);text-align:left;vertical-align:top;';
    $num = 'padding:.4rem .6rem;border-bottom:1px solid rgba(127,127,127,.2);text-align:right;vertical-align:top;';
@endphp

<x-filament-panels::page>
    <p style="opacity:.8">
        Current month {{ $report['current_period'] }} · checked {{ \App\Filament\Pages\DataHealth::date($report['generated_at']) }} WIB ·
        {{ $lateCount }} late {{ \Illuminate\Support\Str::plural('dataset', $lateCount) }},
        {{ $findingCount }} {{ \Illuminate\Support\Str::plural('check', $findingCount) }} with findings.
        Checks only read the data; nothing is corrected automatically. Results refresh after every upload or edit.
    </p>

    <x-filament::section heading="Monthly datasets" description="Late when the latest month is further behind the current month than the limit.">
        <div style="overflow-x:auto">
            <table style="width:100%;border-collapse:collapse;font-size:.875rem">
                <thead>
                    <tr>
                        <th style="{{ $cell }}">Dataset</th>
                        <th style="{{ $cell }}">Table</th>
                        <th style="{{ $cell }}">Latest month</th>
                        <th style="{{ $num }}">Months behind</th>
                        <th style="{{ $num }}">Limit</th>
                        <th style="{{ $cell }}">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report['periodic'] as $item)
                        @php([$color, $label] = $statusBadge($item['status']))
                        <tr>
                            <td style="{{ $cell }}">{{ $item['label'] }}</td>
                            <td style="{{ $cell }}"><code>{{ $item['table'] }}</code></td>
                            <td style="{{ $cell }}">{{ $item['latest'] ?? '—' }}</td>
                            <td style="{{ $num }}">{{ $item['lag_months'] ?? '—' }}</td>
                            <td style="{{ $num }}">{{ $item['max_lag_months'] }}</td>
                            <td style="{{ $cell }}"><x-filament::badge :color="$color">{{ $label }}</x-filament::badge></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-filament::section>

    <x-filament::section heading="Quality checks" description="Rows that disagree with their master data. Download a check for every row it found.">
        @foreach ($report['quality'] as $check)
            <div style="padding:.75rem 0;border-bottom:1px solid rgba(127,127,127,.2)">
                <div style="display:flex;gap:.75rem;align-items:center;justify-content:space-between;flex-wrap:wrap">
                    <div>
                        <strong>{{ $check['label'] }}</strong>
                        <div style="opacity:.75;font-size:.8125rem">{{ $check['description'] }}</div>
                    </div>
                    <div style="display:flex;gap:.5rem;align-items:center">
                        @if ($check['count'] > 0)
                            <x-filament::badge color="danger">{{ number_format($check['count'], 0, ',', '.') }} {{ $check['unit'] }}</x-filament::badge>
                            <x-filament::button size="sm" color="success" icon="heroicon-o-arrow-down-tray" wire:click="download('{{ $check['key'] }}')">
                                Excel
                            </x-filament::button>
                        @else
                            <x-filament::badge color="success">OK</x-filament::badge>
                        @endif
                    </div>
                </div>

                @if ($check['sample'] !== [])
                    <details style="margin-top:.5rem">
                        <summary style="cursor:pointer;font-size:.8125rem">
                            Show {{ count($check['sample']) }} of {{ number_format($check['count'], 0, ',', '.') }}
                        </summary>
                        <div style="overflow-x:auto;margin-top:.5rem">
                            <table style="width:100%;border-collapse:collapse;font-size:.8125rem">
                                <thead>
                                    <tr>
                                        @foreach (array_keys($check['sample'][0]) as $column)
                                            <th style="{{ $cell }}"><code>{{ $column }}</code></th>
                                        @endforeach
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($check['sample'] as $row)
                                        <tr>
                                            @foreach ($row as $value)
                                                <td style="{{ $cell }}">{{ $value ?? '—' }}</td>
                                            @endforeach
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </details>
                @endif
            </div>
        @endforeach
    </x-filament::section>

    <x-filament::section heading="Snapshot tables" description="Last time each table changed. Not marked late unless a maximum age is set in config/data_health.php." collapsible collapsed>
        <div style="overflow-x:auto">
            <table style="width:100%;border-collapse:collapse;font-size:.875rem">
                <thead>
                    <tr>
                        <th style="{{ $cell }}">Table</th>
                        <th style="{{ $num }}">Rows</th>
                        <th style="{{ $cell }}">Last updated (WIB)</th>
                        <th style="{{ $num }}">Days ago</th>
                        <th style="{{ $cell }}">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report['snapshots'] as $item)
                        @php([$color, $label] = $statusBadge($item['status']))
                        <tr>
                            <td style="{{ $cell }}">{{ $item['label'] }}</td>
                            <td style="{{ $num }}">{{ number_format($item['rows'], 0, ',', '.') }}</td>
                            <td style="{{ $cell }}">{{ \App\Filament\Pages\DataHealth::date($item['updated_at']) }}</td>
                            <td style="{{ $num }}">{{ $item['age_days'] ?? '—' }}</td>
                            <td style="{{ $cell }}"><x-filament::badge :color="$color">{{ $label }}</x-filament::badge></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-filament::section>
</x-filament-panels::page>
