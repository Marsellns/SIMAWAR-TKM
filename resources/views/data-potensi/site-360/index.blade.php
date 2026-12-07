@extends('layouts.app')

@section('title', ($siteId !== '' ? $siteId.' — ' : '').'Site 360° — SIMAWAR')

@php
    $rp = fn ($value) => $value === null ? '-' : 'Rp '.number_format((float) $value, 0, ',', '.');
    $text = fn ($value) => $value === null || $value === '' ? '-' : $value;
    $empty = fn (string $what) => '<p class="text-muted small mb-0">No '.e($what).' recorded for this site.</p>';
    $leaseTone = fn (string $status) => match ($status) {
        \App\Support\LeaseStatus::EXPIRED => 'danger',
        \App\Support\LeaseStatus::WITHIN_90_DAYS => 'warning',
        \App\Support\LeaseStatus::SAFE => 'success',
        default => 'secondary',
    };
@endphp

@section('content')
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <h1 class="h4 mb-0">Site 360°</h1>
    <form method="GET" action="{{ route('data-potensi.site-360.index') }}" class="d-flex gap-2" role="search">
        <label for="site-360-search" class="visually-hidden">Site ID</label>
        <input id="site-360-search" name="site" value="{{ $siteId }}" class="form-control" placeholder="Site ID, e.g. JKT001" required maxlength="100">
        <button class="btn btn-brand">Show</button>
    </form>
</div>

@if ($siteId === '')
    <div class="card"><div class="card-body">
        <p class="mb-0">Enter a Site ID to see its P&amp;L, Sewa Lahan, Combat, Listrik PLN, Inbuilding, Asset Tower, equipment, BAPSS, and recent changes on one page.</p>
    </div></div>
@elseif ($profile === null)
    <div class="alert alert-warning" role="status">No module has data for Site ID <strong>{{ $siteId }}</strong>. Check the spelling or search it in Search All Resource.</div>
@else
    <div class="card mb-3"><div class="card-body">
        <div class="d-flex flex-wrap justify-content-between gap-2">
            <div>
                <div class="text-muted small">Site ID</div>
                <div class="fs-4 fw-semibold" data-site-360-id>{{ $profile['site_id'] }}</div>
                <div>{{ $text($profile['site_name']) }}</div>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-start">
                @php
                    $latestPnl = $profile['pnl'][0] ?? null;
                    $badges = [
                        ['Latest P&L', $latestPnl ? ($latestPnl['is_anomaly'] ? 'Anomali' : ($latestPnl['profit_loss'] > 0 ? 'Profit' : 'Loss')) : 'No data',
                            $latestPnl && ! $latestPnl['is_anomaly'] ? ($latestPnl['profit_loss'] > 0 ? 'success' : 'danger') : 'secondary'],
                        ['Bill anomalies (>50%)', count($profile['pln_anomalies']) + count($profile['ibc_anomalies']),
                            count($profile['pln_anomalies']) + count($profile['ibc_anomalies']) > 0 ? 'danger' : 'success'],
                        ['Leases needing attention', collect([...$profile['sewa_lahan'], ...$profile['combat']])->where('lease_status', '!=', \App\Support\LeaseStatus::SAFE)->count(), 'warning'],
                    ];
                @endphp
                @foreach ($badges as [$label, $value, $tone])
                    <div class="border rounded px-3 py-2 border-{{ $tone }}">
                        <div class="text-muted small">{{ $label }}</div>
                        <div class="fw-semibold text-{{ $tone }}">{{ $value }}</div>
                    </div>
                @endforeach
            </div>
        </div>
        @if ($profile['identity'] !== [])
            <hr>
            <dl class="row small mb-0">
                @foreach ($profile['identity'] as $field => $value)
                    <dt class="col-sm-3 col-lg-2">{{ \Illuminate\Support\Str::headline($field) }}</dt><dd class="col-sm-9 col-lg-4">{{ $text($value) }}</dd>
                @endforeach
            </dl>
        @endif
    </div></div>

    <div class="row g-3">
        <div class="col-xl-6">
            <div class="card h-100"><div class="card-body">
                <div class="d-flex justify-content-between"><h2 class="h6">Profit &amp; Loss (last 12 periods)</h2><a class="small" href="{{ route('pnl.index') }}">Open module</a></div>
                @if ($profile['pnl'] === []) {!! $empty('P&L data') !!} @else
                <div class="table-responsive"><table class="table table-sm mb-0">
                    <thead><tr><th>Period</th><th class="text-end">Revenue</th><th class="text-end">Cost</th><th class="text-end">Profit/Loss</th></tr></thead>
                    <tbody>@foreach ($profile['pnl'] as $row)
                        <tr><td>{{ $row['period'] }} @if ($row['is_anomaly'])<span class="badge bg-secondary">Anomali</span>@endif</td>
                            <td class="text-end">{{ $rp($row['revenue']) }}</td><td class="text-end">{{ $rp($row['cost']) }}</td>
                            <td class="text-end {{ $row['profit_loss'] < 0 ? 'text-danger' : 'text-success' }}">{{ $rp($row['profit_loss']) }}</td></tr>
                    @endforeach</tbody>
                </table></div>
                @endif
            </div></div>
        </div>

        <div class="col-xl-6">
            <div class="card h-100"><div class="card-body">
                <h2 class="h6">Sewa Lahan &amp; Combat</h2>
                @foreach (['sewa_lahan' => ['Sewa Lahan', 'infrastruktur.sewa-lahan.index'], 'combat' => ['Combat', 'infrastruktur.combat.index']] as $key => [$label, $route])
                    <div class="d-flex justify-content-between mt-2"><strong class="small">{{ $label }}</strong><a class="small" href="{{ route($route) }}">Open module</a></div>
                    @if ($profile[$key] === []) {!! $empty($label.' contract') !!} @else
                    <div class="table-responsive"><table class="table table-sm mb-2">
                        <thead><tr><th>Year</th><th>No PKS</th><th>End date</th><th>Status</th><th class="text-end">Harga</th></tr></thead>
                        <tbody>@foreach ($profile[$key] as $lease)
                            <tr><td>{{ $text($lease['year']) }}</td><td>{{ $text($lease['no_pks']) }}</td><td>{{ $text($lease['end_date']) }}</td>
                                <td><span class="badge bg-{{ $leaseTone($lease['lease_status']) }}">{{ $lease['lease_status'] }}</span><div class="small text-muted">{{ $text($lease['status_perpanjangan']) }}</div></td>
                                <td class="text-end">{{ $rp($lease['price']) }}</td></tr>
                        @endforeach</tbody>
                    </table></div>
                    @endif
                @endforeach
            </div></div>
        </div>

        <div class="col-xl-6">
            <div class="card h-100"><div class="card-body">
                <div class="d-flex justify-content-between"><h2 class="h6">Listrik PLN (Centralized)</h2><a class="small" href="{{ route('electricity.centralized.listrik-pln.index') }}">Open module</a></div>
                @if ($profile['pln_accounts'] === []) {!! $empty('PLN account') !!} @else
                <div class="small mb-2">
                    @foreach ($profile['pln_accounts'] as $account)
                        <div>ID Pelanggan <strong>{{ $account['id_pelanggan'] }}</strong> · {{ $text($account['daya_va']) }} VA · {{ $text($account['gol_tarif']) }} · {{ $text($account['status_aktif_site']) }}</div>
                    @endforeach
                </div>
                @endif
                @if ($profile['pln_anomalies'] !== [])
                    <div class="alert alert-danger small py-2">Bill increase above 50%:
                        @foreach ($profile['pln_anomalies'] as $anomaly) {{ $anomaly['period'] }} (+{{ number_format($anomaly['increase'], 1, ',', '.') }}%)@if (! $loop->last), @endif @endforeach
                    </div>
                @endif
                @if ($profile['pln_payments'] !== [])
                <div class="table-responsive"><table class="table table-sm mb-0">
                    <thead><tr><th>Period</th><th>ID Pelanggan</th><th class="text-end">Tagihan</th><th>Status</th></tr></thead>
                    <tbody>@foreach ($profile['pln_payments'] as $payment)
                        <tr><td>{{ $payment['period'] }}</td><td>{{ $payment['id_pelanggan'] }}</td><td class="text-end">{{ $rp($payment['amount']) }}</td><td>{{ $text($payment['status']) }}</td></tr>
                    @endforeach</tbody>
                </table></div>
                @endif
            </div></div>
        </div>

        <div class="col-xl-6">
            <div class="card h-100"><div class="card-body">
                <div class="d-flex justify-content-between"><h2 class="h6">Listrik Inbuilding</h2><a class="small" href="{{ route('electricity.inbuilding.input-tagihan-ibc.index') }}">Open module</a></div>
                @if ($profile['inbuilding'] === null && $profile['ibc_payments'] === []) {!! $empty('Inbuilding data') !!} @else
                    @if ($profile['inbuilding'])
                        <div class="small mb-2">Status <strong>{{ $text($profile['inbuilding']['status']) }}</strong> · BM {{ $text($profile['inbuilding']['nama_bm']) }} · Daya {{ $text($profile['inbuilding']['daya']) }}</div>
                    @endif
                    @if ($profile['ibc_anomalies'] !== [])
                        <div class="alert alert-danger small py-2">Bill increase above 50%:
                            @foreach ($profile['ibc_anomalies'] as $anomaly) {{ $anomaly['period'] }} (+{{ number_format($anomaly['increase'], 1, ',', '.') }}%)@if (! $loop->last), @endif @endforeach
                        </div>
                    @endif
                    @if ($profile['ibc_payments'] !== [])
                    <div class="table-responsive"><table class="table table-sm mb-0">
                        <thead><tr><th>Period</th><th>Invoice</th><th class="text-end">Tagihan</th><th>Status</th></tr></thead>
                        <tbody>@foreach ($profile['ibc_payments'] as $payment)
                            <tr><td>{{ $payment['period'] }}</td><td>{{ $text($payment['invoice']) }}</td><td class="text-end">{{ $rp($payment['amount']) }}</td><td>{{ $text($payment['status']) }}</td></tr>
                        @endforeach</tbody>
                    </table></div>
                    @endif
                @endif
            </div></div>
        </div>

        <div class="col-xl-6">
            <div class="card h-100"><div class="card-body">
                <div class="d-flex justify-content-between"><h2 class="h6">Asset Tower</h2><a class="small" href="{{ route('data-potensi.asset-tower.index') }}">Open module</a></div>
                @if ($profile['assets'] === []) {!! $empty('asset') !!} @else
                <div class="table-responsive"><table class="table table-sm mb-0">
                    <thead><tr><th>Part Name</th><th>Brand</th><th>Owner</th><th>Ownership Status</th></tr></thead>
                    <tbody>@foreach ($profile['assets'] as $asset)
                        <tr><td>{{ $text($asset['part_name']) }}</td><td>{{ $text($asset['brand']) }}</td><td>{{ $text($asset['owner']) }}</td><td>{{ $text($asset['ownership_status']) }}</td></tr>
                    @endforeach</tbody>
                </table></div>
                @endif
            </div></div>
        </div>

        <div class="col-xl-6">
            <div class="card h-100"><div class="card-body">
                <div class="d-flex justify-content-between"><h2 class="h6">Equipment ({{ number_format($profile['equipment_total'], 0, ',', '.') }})</h2><a class="small" href="{{ route('equipment-relocation.index') }}">Open module</a></div>
                @if ($profile['equipment'] === []) {!! $empty('equipment') !!} @else
                @if ($profile['equipment_total'] > count($profile['equipment']))<p class="small text-muted">Showing {{ count($profile['equipment']) }} of {{ number_format($profile['equipment_total'], 0, ',', '.') }} items.</p>@endif
                <div class="table-responsive"><table class="table table-sm mb-0">
                    <thead><tr><th>Kode Unik</th><th>Group</th><th>Type</th><th>Utilization</th><th>Safe to Reloc</th></tr></thead>
                    <tbody>@foreach ($profile['equipment'] as $item)
                        <tr><td>{{ $item['uniq_key'] }}</td><td>{{ $text($item['equipment_group']) }}</td><td>{{ $text($item['equipment_type']) }}</td><td>{{ $text($item['utilization_status']) }}</td><td>{{ $text($item['safe_to_reloc']) }}</td></tr>
                    @endforeach</tbody>
                </table></div>
                @endif
            </div></div>
        </div>

        <div class="col-xl-6">
            <div class="card h-100"><div class="card-body">
                <h2 class="h6">BAPSS</h2>
                @if ($profile['bapss'] === []) {!! $empty('BAPSS document') !!} @else
                <ul class="small mb-0">@foreach ($profile['bapss'] as $document)
                    <li>BAPSS {{ $text($document['tgl_bapss']) }} · Dismantle {{ $text($document['tgl_dismantle']) }}@if ($document['has_pdf']) · PDF available @endif @if ($document['remark'])<div class="text-muted">{{ $document['remark'] }}</div>@endif</li>
                @endforeach</ul>
                @endif
            </div></div>
        </div>

        <div class="col-xl-6">
            <div class="card h-100"><div class="card-body">
                <h2 class="h6">Recent changes</h2>
                @if ($profile['activity'] === []) {!! $empty('audited change') !!} @else
                <ul class="list-unstyled small mb-0">@foreach ($profile['activity'] as $entry)
                    <li class="mb-2">
                        <strong>{{ $entry['at']?->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</strong> · {{ $entry['user'] ?? 'System / import' }} · {{ ucfirst((string) $entry['event']) }} {{ $entry['subject'] }}
                        <div class="text-muted">{{ implode('; ', $entry['changes']) }}</div>
                    </li>
                @endforeach</ul>
                @endif
            </div></div>
        </div>
    </div>
@endif
@endsection
