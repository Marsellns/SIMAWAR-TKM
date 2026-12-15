<!DOCTYPE html>
{{-- Laporan eksekutif SIMAWAR (dompdf): CSS sederhana, tanpa flexbox. --}}
@php
    $rp = fn ($value) => 'Rp '.number_format((float) $value, 0, ',', '.');
    $num = fn ($value) => number_format((float) $value, 0, ',', '.');
    $pct = fn ($value) => number_format((float) $value, 1, ',', '.').'%';
@endphp
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Laporan Eksekutif SIMAWAR — {{ $report['period_label'] }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1a1a1a; margin: 28px 36px; }
        .header { border-bottom: 2px solid #d9232e; padding-bottom: 8px; margin-bottom: 14px; }
        .header h1 { font-size: 16px; margin: 0; }
        .header p { margin: 3px 0 0; color: #555; }
        h2 { font-size: 12px; margin: 16px 0 6px; padding-bottom: 3px; border-bottom: 1px solid #ccc; color: #d9232e; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 6px; }
        th, td { padding: 4px 6px; border: 1px solid #bbb; text-align: left; vertical-align: top; }
        th { background: #f3f4f6; }
        td.num, th.num { text-align: right; }
        table.kpi td { width: 25%; border: 1px solid #ddd; }
        .kpi-label { color: #666; font-size: 9px; }
        .kpi-value { font-size: 13px; font-weight: bold; }
        .neg { color: #b91c1c; }
        .note { color: #666; font-size: 9px; }
        .footer { margin-top: 18px; font-size: 8px; color: #777; border-top: 1px solid #ccc; padding-top: 6px; }
    </style>
</head>
<body>
<div class="header">
    <h1>Laporan Eksekutif SIMAWAR — {{ $report['period_label'] }}</h1>
    <p>Periode aktivitas: {{ $report['window_label'] }} &nbsp;|&nbsp; Dibuat: {{ $report['generated_at']->locale('id')->translatedFormat('j F Y, H:i') }} WIB</p>
</div>

<h2>1. Profit &amp; Loss</h2>
@if ($report['pnl'] === null)
    <p class="note">Data P&amp;L belum tersedia.</p>
@else
    @php $s = $report['pnl']['summary']; @endphp
    <p class="note">Periode data terbaru: {{ $report['pnl']['period_label'] }}. Baris bertanda anomali ({{ $num($s['excluded_anomaly_rows']) }}) tidak dihitung dalam nominal.</p>
    <table class="kpi">
        <tr>
            <td><div class="kpi-label">Total site</div><div class="kpi-value">{{ $num($s['total_sites']) }}</div></td>
            <td><div class="kpi-label">Site profit</div><div class="kpi-value">{{ $num($s['profit']) }}</div></td>
            <td><div class="kpi-label">Site loss</div><div class="kpi-value neg">{{ $num($s['loss']) }}</div></td>
            <td><div class="kpi-label">Tidak aktif</div><div class="kpi-value">{{ $num($s['inactive']) }}</div></td>
        </tr>
        <tr>
            <td><div class="kpi-label">Revenue</div><div class="kpi-value">{{ $rp($s['total_revenue']) }}</div></td>
            <td><div class="kpi-label">Cost</div><div class="kpi-value">{{ $rp($s['total_cost']) }}</div></td>
            <td colspan="2"><div class="kpi-label">Profit / Loss</div><div class="kpi-value {{ $s['total_profit_loss'] < 0 ? 'neg' : '' }}">{{ $rp($s['total_profit_loss']) }}</div></td>
        </tr>
    </table>
    @if ($report['pnl']['top_loss'] !== [])
        <p><strong>10 site dengan loss terbesar</strong></p>
        <table>
            <tr><th>Site ID</th><th>Nama site</th><th class="num">Revenue</th><th class="num">Cost</th><th class="num">Profit/Loss</th></tr>
            @foreach ($report['pnl']['top_loss'] as $row)
                <tr><td>{{ $row['site_id'] }}</td><td>{{ $row['site_name'] }}</td><td class="num">{{ $rp($row['revenue']) }}</td><td class="num">{{ $rp($row['cost']) }}</td><td class="num neg">{{ $rp($row['profit_loss']) }}</td></tr>
            @endforeach
        </table>
    @endif
@endif

<h2>2. Anomali Tagihan Listrik (kenaikan &gt; {{ $report['electricity']['threshold'] }}%)</h2>
<table class="kpi">
    <tr>
        <td><div class="kpi-label">Centralized PLN</div><div class="kpi-value">{{ $num($report['electricity']['centralized_count']) }}</div></td>
        <td><div class="kpi-label">Inbuilding</div><div class="kpi-value">{{ $num($report['electricity']['inbuilding_count']) }}</div></td>
        <td colspan="2" class="note">Seluruh periode yang tersedia pada data anomali, sama dengan email peringatan harian.</td>
    </tr>
</table>
@foreach (['top_centralized' => 'Kenaikan tertinggi — Centralized PLN', 'top_inbuilding' => 'Kenaikan tertinggi — Inbuilding'] as $key => $title)
    @if ($report['electricity'][$key] !== [])
        <p><strong>{{ $title }}</strong></p>
        <table>
            <tr><th>Site ID</th><th>Periode</th><th class="num">Sebelumnya</th><th class="num">Saat ini</th><th class="num">Kenaikan</th></tr>
            @foreach ($report['electricity'][$key] as $row)
                <tr><td>{{ $row['site_id'] }}@if ($row['site_name']) — {{ $row['site_name'] }}@endif</td><td>{{ $row['period'] }}</td><td class="num">{{ $rp($row['previous']) }}</td><td class="num">{{ $rp($row['current']) }}</td><td class="num neg">{{ $pct($row['increase']) }}</td></tr>
            @endforeach
        </table>
    @endif
@endforeach

<p><strong>Anomali Pola</strong> <span class="note">— tagihan terbaru dibanding median riwayat rekening/site itu sendiri (tambahan atas aturan &gt;{{ $report['electricity']['threshold'] }}%).</span></p>
<table class="kpi">
    <tr>
        <td><div class="kpi-label">Centralized PLN</div><div class="kpi-value">{{ $num($report['electricity']['pattern']['centralized']['count']) }}</div><div class="note">dari {{ $num($report['electricity']['pattern']['centralized']['evaluated']) }} rekening dinilai</div></td>
        <td><div class="kpi-label">Inbuilding</div><div class="kpi-value">{{ $num($report['electricity']['pattern']['inbuilding']['count']) }}</div><div class="note">dari {{ $num($report['electricity']['pattern']['inbuilding']['evaluated']) }} site dinilai</div></td>
        <td colspan="2" class="note">Rincian lengkap pada halaman Anomali Tagihan masing-masing.</td>
    </tr>
</table>
@foreach (['centralized' => 'Skor pola tertinggi — Centralized PLN', 'inbuilding' => 'Skor pola tertinggi — Inbuilding'] as $key => $title)
    @if ($report['electricity']['pattern'][$key]['top'] !== [])
        <p><strong>{{ $title }}</strong></p>
        <table>
            <tr><th>Site ID</th><th>Periode</th><th class="num">Median riwayat</th><th class="num">Saat ini</th><th class="num">vs median</th><th class="num">Skor</th></tr>
            @foreach ($report['electricity']['pattern'][$key]['top'] as $row)
                <tr><td>{{ $row['site_id'] }}@if ($row['id_pelanggan']) ({{ $row['id_pelanggan'] }})@endif</td><td>{{ $row['period'] }}</td><td class="num">{{ $rp($row['median']) }}</td><td class="num">{{ $rp($row['current']) }}</td><td class="num neg">{{ $pct($row['increase_percent']) }}</td><td class="num">{{ number_format($row['score'], 1, ',', '.') }}</td></tr>
            @endforeach
        </table>
    @endif
@endforeach

<h2>3. Sewa Lahan &amp; Combat</h2>
<table>
    <tr><th>Kategori</th><th class="num">Total site</th><th class="num">Perlu perhatian</th><th class="num">Berakhir</th><th class="num">≤ 90 hari</th><th class="num">91–180 hari</th><th class="num">Tanpa tanggal akhir</th></tr>
    @foreach ($report['infrastructure'] as $row)
        <tr>
            <td>{{ $row['label'] }}</td>
            <td class="num">{{ $num($row['total_count']) }}</td>
            <td class="num">{{ $num($row['warning_count']) }}</td>
            <td class="num neg">{{ $num($row['status_counts']['expired']) }}</td>
            <td class="num">{{ $num($row['status_counts']['within_90']) }}</td>
            <td class="num">{{ $num($row['status_counts']['within_180']) }}</td>
            <td class="num">{{ $num($row['status_counts']['unknown']) }}</td>
        </tr>
    @endforeach
</table>

<h2>4. PO Monitoring</h2>
<table>
    <tr>@foreach ($report['po']['hq_by_status'] as $status => $total)<th class="num">{{ $status }}</th>@endforeach<th class="num">Total PO HQ</th><th class="num">PO Varcost</th></tr>
    <tr>@foreach ($report['po']['hq_by_status'] as $total)<td class="num">{{ $num($total) }}</td>@endforeach<td class="num">{{ $num($report['po']['hq_total']) }}</td><td class="num">{{ $num($report['po']['varcost_total']) }}</td></tr>
</table>

<h2>5. Presales</h2>
<table>
    <tr>@foreach ($report['presales']['waiting_by_step'] as $step => $total)<th class="num">Menunggu {{ $step }}</th>@endforeach<th class="num">Selesai</th><th class="num">Ditolak</th></tr>
    <tr>@foreach ($report['presales']['waiting_by_step'] as $total)<td class="num">{{ $num($total) }}</td>@endforeach<td class="num">{{ $num($report['presales']['completed_total']) }}</td><td class="num">{{ $num($report['presales']['rejected_total']) }}</td></tr>
</table>

<h2>6. Aktivitas upload Excel ({{ $report['window_label'] }})</h2>
<table class="kpi">
    <tr>
        <td><div class="kpi-label">Berhasil</div><div class="kpi-value">{{ $num($report['imports']['success']) }}</div></td>
        <td><div class="kpi-label">Gagal</div><div class="kpi-value {{ $report['imports']['failed'] > 0 ? 'neg' : '' }}">{{ $num($report['imports']['failed']) }}</div></td>
        <td colspan="2" class="note">Rincian per file tersedia di menu Import History.</td>
    </tr>
</table>

<h2>7. Data Health</h2>
<table>
    <tr><th>Dataset bulanan</th><th>Periode terbaru</th><th class="num">Selisih (bulan)</th><th>Status</th></tr>
    @foreach ($report['data_health']['periodic'] as $item)
        <tr>
            <td>{{ $item['label'] }}</td>
            <td>{{ $item['latest'] ?? '-' }}</td>
            <td class="num">{{ $item['lag_months'] ?? '-' }}</td>
            <td class="{{ $item['status'] === 'late' ? 'neg' : '' }}">{{ ['late' => 'Terlambat', 'empty' => 'Belum ada data'][$item['status']] ?? 'OK' }}</td>
        </tr>
    @endforeach
</table>
<table>
    <tr><th>Pemeriksaan kualitas</th><th class="num">Temuan</th></tr>
    @foreach ($report['data_health']['quality'] as $check)
        <tr>
            <td>{{ $check['label_id'] }}</td>
            <td class="num {{ $check['count'] > 0 ? 'neg' : '' }}">{{ $check['count'] > 0 ? $num($check['count']).' '.$check['unit'] : 'OK' }}</td>
        </tr>
    @endforeach
</table>
<p class="note">Pemeriksaan hanya membaca data; tidak ada data yang dikoreksi otomatis. Contoh baris dan unduhan lengkap tersedia di menu Data Health.</p>

<div class="footer">
    Angka mengikuti data yang tersimpan di SIMAWAR saat laporan dibuat; snapshot P&amp;L, listrik, dan sewa lahan bukan angka per periode aktivitas.
    Laporan dibuat otomatis oleh SIMAWAR.
</div>
</body>
</html>
