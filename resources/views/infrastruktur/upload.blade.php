@extends('layouts.app')

@section('title', 'Upload '.$definition['label'].' — SIMAWAR')
@section('content')
<div class="d-flex justify-content-between align-items-center mb-3">
    <h1 class="h4 mb-0">Upload {{ $definition['label'] }}</h1>
    <a href="{{ route('infrastruktur.'.$dataset.'.index') }}" class="btn btn-outline-secondary btn-sm">← Back</a>
</div>
@if ($errors->any())
    <div class="alert alert-danger">{{ $errors->first() }}</div>
@endif
<div class="card">
 <div class="card-body">
  <form method="POST" enctype="multipart/form-data" action="{{ route('infrastruktur.upload.store', $dataset) }}">
   @csrf
   <label class="form-label fw-semibold" for="dataset-file">File Excel/CSV <span class="text-danger">*</span></label>
   <input id="dataset-file" type="file" name="dataset_file" class="form-control" accept="{{ in_array($dataset, ['sewa-lahan', 'combat'], true) ? '.xlsx,.xls,.xlsm,.csv' : '.xlsx,.xls,.csv' }}" required>
   <small class="text-body-secondary d-block mt-2">Maximum 50 MB. Use the available dataset column format.</small>
   @if (in_array($dataset, ['sewa-lahan', 'combat'], true))
    <div class="form-check mt-3">
     <input class="form-check-input" type="checkbox" name="replace_snapshot" value="1" id="replace-snapshot">
     <label class="form-check-label" for="replace-snapshot">Replace the Sewa Lahan and Combat snapshots according to both workbook sheets</label>
     <div class="form-text">Use for a full update from the Infrastruktur Management workbook. The system backs up both tables before replacing them.</div>
    </div>
   @endif
   <div class="mt-3 d-flex gap-2">
    <button class="btn btn-brand" type="submit">Upload and save</button>
    <a class="btn btn-success" href="{{ route('infrastruktur.upload.template', $dataset) }}">Template Excel</a>
    <a class="btn btn-outline-secondary" href="{{ route('infrastruktur.'.$dataset.'.index') }}">Cancel</a>
   </div>
  </form>
  <div class="alert alert-info mt-4 mb-0">@if ($dataset === 'bapss') The BAPSS upload replaces this module's data. @elseif ($dataset === 'sewa-lahan') The upload adds or updates entries based on Site ID, renewal year, and new PKS number. The Excel template automatically shows the Offer/Nego 1–3 values and stage dates when filled in. The Rebuild workbook automatically shows the process dates that actually exist in the DATA SEWA LAHAN sheet: negotiation, BAK, PKS to Owner/Legal, budget, and paid. Stages that are not recorded stay empty; the system does not treat them as completed. @elseif ($dataset === 'combat') The Rebuild workbook reads the DATABASE COMBAT sheet and merges entries with the stored data. A regular template file adds or updates entries. @elseif ($dataset === 'recurring-tagihan-ipas') Each Excel row is one payment-term detail stored in the detail table and summarized automatically per Site ID. Fill in the Recurring column when available so parallel contracts can be told apart on re-upload. Use the Detail CSV to store source metadata; the per-site summary Excel file cannot be uploaded as details. @else The upload adds new data and updates entries with the same key. Other data is kept. @endif Rows without a Site ID are skipped.</div>
 </div>
</div>
@endsection

