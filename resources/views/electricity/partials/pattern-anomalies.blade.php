{{--
    Anomali Pola: latest bill vs. the account's/site's own median history.
    Expects $patternAnomalies = PatternAnomalyService::detect() and $patternHasAccount (bool).
--}}
@php
    $patternRows = array_slice($patternAnomalies['rows'], 0, 100);
    $patternSettings = config('anomaly.pattern');
    $patternMoney = fn ($value) => $value === null ? '-' : 'Rp '.number_format((float) $value, 0, ',', '.');
    $patternPercent = fn ($value) => $value === null ? '-' : ($value > 0 ? '+' : '').number_format((float) $value, 1, ',', '.').'%';
    // Module-specific viewers cannot open the cross-module Site 360° page.
    $patternLinkSites = auth()->user()?->dashboardViewerRole() === null;
@endphp
<div class="card mt-3" id="pattern-anomalies">
    <div class="card-body">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-2">
            <div>
                <h2 class="h5 mb-1">Anomali Pola <span class="badge bg-danger-subtle text-danger border border-danger-subtle">{{ number_format(count($patternAnomalies['rows']), 0, ',', '.') }}</span></h2>
                <p class="small text-body-secondary mb-0">
                    The latest bill compared with the median of the same {{ $patternHasAccount ? 'account' : 'site' }}'s previous
                    {{ $patternSettings['window_months'] }} months (at least {{ $patternSettings['min_history_months'] }} months of history).
                    Flagged when it is at least {{ rtrim(rtrim(number_format($patternSettings['min_increase_percent'], 1, '.', ''), '0'), '.') }}% above that median
                    and the robust score is at least {{ rtrim(rtrim(number_format($patternSettings['min_score'], 1, '.', ''), '0'), '.') }}.
                    This complements the &gt;50% rule above; it catches steady sites that suddenly rise and ignores sites that always fluctuate.
                    {{ number_format($patternAnomalies['evaluated'], 0, ',', '.') }} {{ $patternHasAccount ? 'accounts' : 'sites' }} had enough history to be evaluated.
                </p>
            </div>
        </div>
        @if ($patternRows === [])
            <p class="text-muted small mb-0">No bill is outside its usual pattern.</p>
        @else
            @if (count($patternAnomalies['rows']) > count($patternRows))
                <p class="small text-muted">Showing the {{ count($patternRows) }} highest scores of {{ number_format(count($patternAnomalies['rows']), 0, ',', '.') }}.</p>
            @endif
            <div class="table-responsive">
                <table class="table table-sm align-middle text-nowrap mb-0">
                    <thead><tr>
                        @if ($patternHasAccount)<th>ID Pelanggan</th>@endif
                        <th>Site ID</th><th>Site Name</th><th>Period</th>
                        <th class="text-end">Current bill</th><th class="text-end">Median ({{ $patternSettings['window_months'] }} mo)</th>
                        <th class="text-end">vs median</th><th class="text-end">Score</th><th class="text-end">vs previous month</th>
                    </tr></thead>
                    <tbody>
                    @foreach ($patternRows as $row)
                        <tr>
                            @if ($patternHasAccount)<td>{{ $row['id_pelanggan'] }}</td>@endif
                            <td>@if ($patternLinkSites)<a href="{{ route('data-potensi.site-360.index', ['site' => $row['site_id']]) }}">{{ $row['site_id'] }}</a>@else{{ $row['site_id'] }}@endif</td>
                            <td>{{ $row['site_name'] ?? '-' }}</td>
                            <td>{{ $row['period'] }}</td>
                            <td class="text-end fw-semibold">{{ $patternMoney($row['current']) }}</td>
                            <td class="text-end">{{ $patternMoney($row['median']) }}</td>
                            <td class="text-end text-danger">{{ $patternPercent($row['increase_percent']) }}</td>
                            <td class="text-end">{{ number_format($row['score'], 1, ',', '.') }}</td>
                            <td class="text-end">
                                {{ $patternPercent($row['month_over_month_percent']) }}
                                @if ($row['over_50_rule'])<span class="badge bg-danger-subtle text-danger border border-danger-subtle ms-1">&gt;50%</span>@endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
