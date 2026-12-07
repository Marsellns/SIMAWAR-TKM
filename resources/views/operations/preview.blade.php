@extends('layouts.app')
@section('title', 'Upload Preview '.$definition[1].' — SIMAWAR')
@section('content')
@php
    $counts = $preview['counts'];
    $samples = $preview['samples'];
    $changesTotal = $counts['created'] + $counts['updated'];
@endphp
<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h1 class="h4 mb-1">Upload Preview: {{ $definition[1] }}</h1>
        <div class="text-muted small">File: <strong>{{ $fileName }}</strong></div>
    </div>
    <a href="{{ route('operations.create', $dataset) }}" class="btn btn-outline-secondary">Back</a>
</div>

<div class="alert alert-info" role="status">
    <strong>Nothing has been saved yet.</strong>
    Review the changes below, then confirm the import. The data is checked again when you confirm, so changes made by others in the meantime are respected.
    This preview expires in {{ $expiresMinutes }} minutes.
</div>

<div class="row g-3 mb-3">
    @foreach ([
        ['New rows', $counts['created'], 'success'],
        ['Updated rows', $counts['updated'], 'warning'],
        ['Unchanged rows', $counts['unchanged'], 'secondary'],
        ['Total rows in file', $preview['processed'], 'primary'],
    ] as [$label, $value, $tone])
        <div class="col-6 col-lg-3">
            <div class="card h-100 border-{{ $tone }}">
                <div class="card-body">
                    <div class="text-muted small">{{ $label }}</div>
                    <div class="fs-3 fw-semibold" data-preview-count="{{ \Illuminate\Support\Str::slug($label) }}">{{ number_format($value, 0, ',', '.') }}</div>
                </div>
            </div>
        </div>
    @endforeach
</div>

@if ($changesTotal === 0)
    <div class="alert alert-secondary">Every row already matches the saved data. Importing this file will not change any values.</div>
@endif

@if ($counts['updated'] > 0)
<div class="card mb-3"><div class="card-body">
    <h2 class="h5">Updated rows</h2>
    @if ($counts['updated'] > count($samples['updated']))
        <p class="small text-muted">Showing the first {{ $sampleLimit }} of {{ number_format($counts['updated'], 0, ',', '.') }} updated rows.</p>
    @endif
    <div class="table-responsive"><table class="table table-sm align-middle">
        <thead><tr><th scope="col">Excel row</th><th scope="col">Identity</th><th scope="col">Changes (old → new)</th></tr></thead>
        <tbody>
        @foreach ($samples['updated'] as $sample)
            <tr>
                <td>{{ $sample['row'] }}</td>
                <td>{{ $sample['identity'] }}</td>
                <td>
                    <ul class="list-unstyled mb-0 small">
                        @foreach ($sample['changes'] as $field => [$old, $new])
                            <li><code>{{ $field }}</code>: <span class="text-danger">{{ $old }}</span> → <span class="text-success">{{ $new }}</span></li>
                        @endforeach
                    </ul>
                </td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
</div></div>
@endif

@if ($counts['created'] > 0)
<div class="card mb-3"><div class="card-body">
    <h2 class="h5">New rows</h2>
    @if ($counts['created'] > count($samples['created']))
        <p class="small text-muted">Showing the first {{ $sampleLimit }} of {{ number_format($counts['created'], 0, ',', '.') }} new rows.</p>
    @endif
    <div class="table-responsive"><table class="table table-sm align-middle">
        <thead><tr><th scope="col">Excel row</th><th scope="col">Identity</th></tr></thead>
        <tbody>
        @foreach ($samples['created'] as $sample)
            <tr><td>{{ $sample['row'] }}</td><td>{{ $sample['identity'] }}</td></tr>
        @endforeach
        </tbody>
    </table></div>
</div></div>
@endif

<div class="d-flex flex-wrap gap-2">
    <form method="POST" action="{{ route('operations.preview.confirm', ['dataset' => $dataset, 'token' => $token]) }}">@csrf
        <button class="btn btn-brand">Confirm import</button>
    </form>
    <form method="POST" action="{{ route('operations.preview.cancel', ['dataset' => $dataset, 'token' => $token]) }}">@csrf
        <button class="btn btn-outline-secondary">Cancel</button>
    </form>
</div>
@endsection
@push('scripts')
<script>
    document.querySelectorAll('form[action*="/preview/"]').forEach(form => {
        form.addEventListener('submit', event => {
            if (form.dataset.submitting) { event.preventDefault(); return; }
            form.dataset.submitting = 'true';
            document.querySelectorAll('form[action*="/preview/"] button').forEach(button => { button.disabled = true; });
        });
    });
</script>
@endpush
