@extends('layouts.app')

@section('title', $document->document_title.' — Presales')
@section('page-title', 'Presales Details')

@section('content')
@php
    $uploadApproval = $document->approvals->first(
        fn ($approval) => (int) $approval->step === 1 && $approval->action === 'uploaded'
    );
    $uploadTime = $uploadApproval?->acted_at ?? $document->created_at;
    $uploadActor = $uploadApproval?->approver_name ?: ($document->uploaded_by_name ?: '-');
    $managerApprovals = $document->approvals->reject(
        fn ($approval) => (int) $approval->step === 1 && $approval->action === 'uploaded'
    );
@endphp

<div class="d-flex justify-content-between align-items-start mb-3">
    <div>
        <h1 class="h4 mb-1">{{ $document->document_title }}</h1>
        <p class="text-muted mb-0">{{ $document->document_number ?: 'Number not filled in' }}</p>
    </div>
    <a href="{{ route('presales.index') }}" class="btn btn-outline-secondary">Back</a>
</div>

@if (session('success'))
    <div class="alert alert-success">{{ session('success') }}</div>
@endif

@if ($errors->any())
    <div class="alert alert-danger">{{ $errors->first() }}</div>
@endif

<div class="row g-3">
    <div class="col-lg-8">
        <div class="card mb-3">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="h6 mb-0">Circulation status</h2>
                    <span class="badge text-bg-{{ $document->status === 'Completed' ? 'success' : ($document->status === 'Rejected' ? 'danger' : 'warning') }}">
                        {{ $document->status }}
                    </span>
                </div>

                <div class="row g-2">
                    @foreach ($steps as $step => $label)
                        @php
                            $approved = $document->approvals->first(
                                fn ($approval) => (int) $approval->step === $step && $approval->action === 'approved'
                            );
                            $rejected = $document->approvals->first(
                                fn ($approval) => (int) $approval->step === $step && $approval->action === 'rejected'
                            );
                            $isUpload = $step === 1;
                            $isCompleted = $isUpload ? $uploadTime !== null : $approved !== null;
                            $isActive = $document->current_step === $step
                                && !in_array($document->status, ['Completed', 'Rejected'], true);
                            $stepTime = $isUpload ? $uploadTime : (($approved ?? $rejected)?->acted_at);
                        @endphp

                        <div class="col-12">
                            <div class="border rounded p-3 d-flex align-items-center gap-3">
                                <div class="rounded-circle bg-{{ $isCompleted ? 'success' : ($rejected ? 'danger' : ($isActive ? 'primary' : 'light')) }} text-{{ $isCompleted || $rejected || $isActive ? 'white' : 'dark' }} d-flex align-items-center justify-content-center" style="width:34px;height:34px">
                                    {{ $isCompleted ? '✓' : $step }}
                                </div>
                                <div class="flex-grow-1">
                                    <div class="fw-semibold">{{ $label }}</div>
                                    <small class="text-muted d-block">
                                        @if ($isUpload)
                                            Document uploaded by {{ $uploadActor }}
                                        @elseif ($approved)
                                            Approved by {{ $approved->approver_name }}
                                        @elseif ($rejected)
                                            Rejected by {{ $rejected->approver_name }}
                                        @elseif ($isActive)
                                            Awaiting action
                                        @else
                                            Awaiting previous step
                                        @endif
                                    </small>
                                    @if ($stepTime)
                                        <small class="text-body-secondary d-block mt-1">
                                            Activity time:{{ \App\Models\DocumentCirculation::formatWib($stepTime) }}
                                        </small>
                                    @endif
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>

        @if ($canAct)
            <div class="card mb-3">
                <div class="card-body">
                    <h2 class="h6">{{ $document->currentStepName() }} action</h2>
                    <form id="presalesStatusForm" method="POST" action="{{ route('presales.status', $document) }}">
                        @csrf
                        <input type="hidden" name="action" id="presalesAction" value="approve">
                        <input type="hidden" name="confirm_rejection" id="presalesRejectConfirmation" value="">
                        <textarea class="form-control mb-2" name="comments" id="presalesComments" rows="3" placeholder="Approval comment / rejection reason (required if rejected)">{{ old('comments') }}</textarea>
                        <div class="d-flex gap-2">
                            <button name="action" value="approve" class="btn btn-success">Approve &amp; forward</button>
                            <button type="button" class="btn btn-outline-danger" id="presalesRejectTrigger">Reject</button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="modal fade" id="presalesRejectModal" tabindex="-1" aria-labelledby="presalesRejectModalLabel" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h2 class="modal-title fs-5" id="presalesRejectModalLabel">Confirm document rejection</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <p class="mb-2">Are you sure you want to reject this document?</p>
                            <p class="small text-muted mb-0">Rejection stops the approval flow and sends a notification to the uploader and the related Presales managers.</p>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="button" class="btn btn-danger" id="presalesRejectConfirm">Yes, reject document</button>
                        </div>
                    </div>
                </div>
            </div>
        @endif

        <div class="card">
            <div class="card-body">
                <h2 class="h6">Time &amp; action history</h2>
                <div class="border-bottom py-2">
                    <div class="d-flex justify-content-between gap-3">
                        <span class="fw-semibold">{{ $uploadActor }} — Uploaded</span>
                        <small class="text-nowrap text-body-secondary">{{ \App\Models\DocumentCirculation::formatWib($uploadTime) }}</small>
                    </div>
                    <span class="badge text-bg-success">Document uploaded</span>
                </div>

                @forelse ($managerApprovals as $approval)
                    @php
                        $wasApproved = $approval->action === 'approved';
                        $actionLabel = $wasApproved ? 'Approved' : 'Rejected';
                    @endphp
                    <div class="border-bottom py-2">
                        <div class="d-flex justify-content-between gap-3">
                            <span class="fw-semibold">{{ $approval->approver_name }} — {{ $steps[$approval->step] ?? 'Step '.$approval->step }}</span>
                            <small class="text-nowrap text-body-secondary">{{ \App\Models\DocumentCirculation::formatWib($approval->acted_at) }}</small>
                        </div>
                        <span class="badge text-bg-{{ $wasApproved ? 'success' : 'danger' }}">{{ $actionLabel }}</span>
                        @if ($approval->comments)
                            <div class="small text-muted mt-1">{{ $approval->comments }}</div>
                        @endif
                    </div>
                @empty
                    <p class="text-muted mb-0 pt-3">No manager action yet.</p>
                @endforelse
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card">
            <div class="card-body">
                <h2 class="h6">Document information</h2>
                <dl class="row small mb-0">
                    <dt class="col-5">File</dt>
                    <dd class="col-7"><a target="_blank" rel="noopener" href="{{ route('presales.file', $document) }}">{{ $document->file_name }}</a></dd>
                    <dt class="col-5">Uploader</dt>
                    <dd class="col-7">{{ $uploadActor }}</dd>
                    <dt class="col-5">Upload date</dt>
                    <dd class="col-7">{{ \App\Models\DocumentCirculation::formatWib($uploadTime) }}</dd>
                    <dt class="col-5">Time zone</dt>
                    <dd class="col-7">WIB (Asia/Jakarta)</dd>
                    @if ($document->rejected_reason)
                        <dt class="col-5 text-danger">Notes</dt>
                        <dd class="col-7 text-danger">{{ $document->rejected_reason }}</dd>
                    @endif
                </dl>
            </div>
        </div>
    </div>
</div>
@endsection

@if ($canAct)
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('presalesStatusForm');
    const action = document.getElementById('presalesAction');
    const confirmation = document.getElementById('presalesRejectConfirmation');
    const comments = document.getElementById('presalesComments');
    const rejectTrigger = document.getElementById('presalesRejectTrigger');
    const rejectConfirm = document.getElementById('presalesRejectConfirm');
    const modalElement = document.getElementById('presalesRejectModal');

    if (!form || !action || !confirmation || !comments || !rejectTrigger || !rejectConfirm || !modalElement) return;

    rejectTrigger.addEventListener('click', () => {
        if (comments.value.trim() === '') {
            comments.setCustomValidity('A rejection reason is required.');
            comments.reportValidity();
            comments.setCustomValidity('');
            comments.focus();
            return;
        }

        bootstrap.Modal.getOrCreateInstance(modalElement).show();
    });

    rejectConfirm.addEventListener('click', () => {
        action.value = 'reject';
        confirmation.value = '1';
        form.requestSubmit();
    });
});
</script>
@endpush
@endif
