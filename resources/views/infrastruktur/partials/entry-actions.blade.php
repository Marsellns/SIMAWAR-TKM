@role('admin')
<div class="d-flex flex-wrap gap-2" aria-label="Add data options">
    <button type="button" class="btn btn-sm btn-brand" data-bs-toggle="modal" data-bs-target="#infrastructureManualModal" aria-haspopup="dialog">Add Manually</button>
    <a href="{{ route('infrastruktur.upload', $dataset) }}" class="btn btn-sm btn-outline-brand">Upload Excel</a>
</div>
@endrole
