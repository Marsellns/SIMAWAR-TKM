<div class="d-flex align-items-center gap-1 justify-content-end">
    <button type="button"
            class="btn btn-outline-warning btn-sm btn-edit-inbuilding"
            data-id="{{ $item->id }}"
            title="Edit Data">
        Edit
    </button>

    <form action="{{ route('electricity.inbuilding.listrik-inbuilding.destroy', $item) }}" method="POST" class="d-inline" onsubmit="return confirm('Are you sure you want to delete the Listrik Inbuilding data for site {{ $item->site_id }}?');">
        @csrf
        @method('DELETE')
        <button type="submit" class="btn btn-outline-danger btn-sm" title="Delete Data">
            Delete
        </button>
    </form>
</div>
