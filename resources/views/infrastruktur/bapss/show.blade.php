@extends('layouts.app')
@section('title', 'BAPSS Details — SIMAWAR')
@section('content')
<div class="d-flex justify-content-between align-items-center mb-3">
 <h1 class="h4 mb-0">BAPSS Details — {{ $bapss->site_code }}</h1>
 <div class="d-flex gap-2"><a href="{{ route('infrastruktur.bapss.index') }}" class="btn btn-outline-secondary btn-sm">← Back</a>@role('admin')<a href="{{ route('infrastruktur.bapss.edit', $bapss) }}" class="btn btn-brand btn-sm">Edit</a>@endrole</div>
</div>
<div class="card"><div class="card-body">
 <dl class="row mb-0">
  @foreach(['site_code'=>'Site ID','site_name'=>'Site Name','tgl_bapss'=>'Tgl BAPSS','tgl_dismantle'=>'Tgl Dismantle','remark'=>'Remark','update_by'=>'Update By','tgl_update'=>'Tgl Update'] as $field=>$label)
   <dt class="col-sm-3">{{ $label }}</dt><dd class="col-sm-9">{{ $bapss->{$field} ?? '-' }}</dd>
  @endforeach
  <dt class="col-sm-3">PDF BAPSS</dt><dd class="col-sm-9">@if($bapss->pdfAvailable('pdf_bapss'))<a target="_blank" rel="noopener" href="{{ route('infrastruktur.bapss.file', [$bapss, 'bapss']) }}">Open PDF</a>@else {{ $bapss->missingPdfLabel('pdf_bapss') }} @endif</dd>
  <dt class="col-sm-3">PDF BA Dismantle</dt><dd class="col-sm-9">@if($bapss->pdfAvailable('pdf_ba_dismantle'))<a target="_blank" rel="noopener" href="{{ route('infrastruktur.bapss.file', [$bapss, 'dismantle']) }}">Open PDF</a>@else {{ $bapss->missingPdfLabel('pdf_ba_dismantle') }} @endif</dd>
 </dl>
</div></div>
@endsection
