@extends('layouts.app')

@section('title', 'Site Map — Infrastruktur Management — SIMAWAR')

@php
    $statusColors = [
        \App\Support\LeaseStatus::EXPIRED => '#b91c1c',
        \App\Support\LeaseStatus::WITHIN_90_DAYS => '#ea580c',
        \App\Support\LeaseStatus::WITHIN_180_DAYS => '#ca8a04',
        \App\Support\LeaseStatus::NO_END_DATE => '#6b7280',
        \App\Support\LeaseStatus::SAFE => '#15803d',
    ];
    $missingTotal = array_sum($withoutCoordinates);
@endphp

@section('content')
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div>
        <h1 class="h4 mb-1">Site Map</h1>
        <p class="small text-body-secondary mb-0">Sewa Lahan and Combat sites with stored coordinates. Marker colour shows the lease status; a ring marks a site with a loss (dark) or a bill anomaly (purple).</p>
    </div>
</div>

<div class="card" data-site-overview-map
     data-data-url="{{ route('infrastruktur.site-map.data') }}"
     data-site360-url="{{ route('data-potensi.site-360.index') }}"
     data-status-colors='@json($statusColors)'>
    <div class="card-body">
        <div class="d-flex flex-wrap align-items-center gap-3 mb-2" data-simaster-filter-panel="Filter Site Map">
            @foreach (['sewa_lahan' => 'Sewa Lahan', 'combat' => 'Combat'] as $value => $label)
                <div class="form-check form-check-inline mb-0">
                    <input class="form-check-input" type="checkbox" id="map-{{ $value }}" value="{{ $value }}" data-map-category checked>
                    <label class="form-check-label small" for="map-{{ $value }}">{{ $label }} ({{ number_format($totals[$value] ?? 0, 0, ',', '.') }})</label>
                </div>
            @endforeach
            <div class="d-flex align-items-center gap-2">
                <label for="map-status" class="form-label mb-0 small fw-semibold">Lease status:</label>
                <select id="map-status" class="form-select form-select-sm" style="width:auto" data-map-status>
                    <option value="">All</option>
                    @foreach (array_keys($statusColors) as $status)
                        <option value="{{ $status }}">{{ $status }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-check mb-0"><input class="form-check-input" type="checkbox" id="map-loss" data-map-loss><label class="form-check-label small" for="map-loss">Loss only</label></div>
            <div class="form-check mb-0"><input class="form-check-input" type="checkbox" id="map-bill" data-map-bill><label class="form-check-label small" for="map-bill">Bill anomaly only</label></div>
            <span class="small text-muted ms-auto" data-map-count aria-live="polite">Loading map…</span>
        </div>

        <div data-map-canvas class="site-overview-map" role="region" aria-label="Map of Sewa Lahan and Combat sites"></div>

        <div class="d-flex flex-wrap gap-3 small mt-2">
            @foreach ($statusColors as $status => $color)
                <span class="d-inline-flex align-items-center gap-1"><span class="site-map-dot" style="background: {{ $color }}"></span>{{ $status }}</span>
            @endforeach
            <span class="d-inline-flex align-items-center gap-1"><span class="site-map-dot site-map-ring" style="border-color: #111827"></span>Loss (latest P&amp;L)</span>
            <span class="d-inline-flex align-items-center gap-1"><span class="site-map-dot site-map-ring" style="border-color: #7c3aed"></span>Bill anomaly</span>
        </div>
        @if ($missingTotal > 0)
            <p class="small text-muted mt-2 mb-0">
                {{ number_format($missingTotal, 0, ',', '.') }} sites have no coordinates yet
                (Sewa Lahan {{ number_format($withoutCoordinates['sewa_lahan'] ?? 0, 0, ',', '.') }}, Combat {{ number_format($withoutCoordinates['combat'] ?? 0, 0, ',', '.') }})
                and are not shown. Fill Latitude/Longitude in the module upload or manual entry to add them.
            </p>
        @endif
    </div>
</div>
@endsection

@push('styles')
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/leaflet.markercluster@1.5.3/dist/MarkerCluster.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/leaflet.markercluster@1.5.3/dist/MarkerCluster.Default.css">
<style>
    .site-overview-map { height: 640px; max-height: 75vh; border-radius: .5rem; z-index: 0; }
    .site-map-dot { display: inline-block; width: 12px; height: 12px; border-radius: 50%; }
    .site-map-ring { background: #fff; border: 3px solid; }
</style>
@endpush

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="https://cdn.jsdelivr.net/npm/leaflet.markercluster@1.5.3/dist/leaflet.markercluster.js"></script>
<script src="{{ asset('js/site-overview-map.js') }}"></script>
@endpush
