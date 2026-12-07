@extends('layouts.app')

@section('title', 'Upload Excel Profit & Loss — SIMAWAR')

@section('content')
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h1 class="h4 mb-0">Upload Excel Profit &amp; Loss</h1>
        <a href="{{ route('pnl.index') }}" class="btn btn-outline-secondary btn-sm">← Back</a>
    </div>

    @if (session('success'))
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            {{ session('success') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    @endif

    @if ($errors->has('pnl_file'))
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            {{ $errors->first('pnl_file') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    @endif

    <div class="card">
        <div class="card-header">
            <h5 class="mb-0">Upload PnL Data</h5>
        </div>
        <div class="card-body">
            <form method="POST" action="{{ route('pnl.upload.store') }}" enctype="multipart/form-data">
                @csrf
                <div class="row g-3 mb-3">
                    <div class="col-12 col-md-7">
                        <label for="pnl-file" class="form-label fw-semibold">Excel File <span class="text-danger">*</span></label>
                        <input id="pnl-file" type="file" name="pnl_file" class="form-control form-control-sm" accept=".xls,.xlsx" required>
                        <small class="text-body-secondary">Format .xls or .xlsx, maximum 50 MB. Headers start on row 2.</small>
                    </div>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button type="submit" class="btn btn-brand btn-sm">Upload Excel</button>
                    <a href="{{ route('pnl.template') }}" class="btn btn-success btn-sm">Template Excel</a>
                    <a href="{{ route('pnl.index') }}" class="btn btn-outline-secondary btn-sm">← Back</a>
                </div>
            </form>

            <hr class="my-4">
            <h6 class="fw-semibold mb-2">Format Guide</h6>
            <div class="alert alert-info mb-0">
                <ul class="mb-0">
                    <li>Use the <strong>Template Excel</strong> button to download the official PnL format.</li>
                    <li>The first row is the title; the column headers are on row 2.</li>
                    <li>The <strong>Site ID</strong> column is required.</li>
                    <li>Data with the same Site ID and period is updated, while new data is added.</li>
                    <li>Use the column format from the template. New periods can be added with Rev and Cost columns in a format like <strong>Rev Jul-26</strong> and <strong>Cost Jul-26</strong>.</li>
                </ul>
            </div>
        </div>
    </div>
@endsection
