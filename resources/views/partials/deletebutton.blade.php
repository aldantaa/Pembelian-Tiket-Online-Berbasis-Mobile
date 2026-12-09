<form method="POST"
      action="{{ $action }}"
      data-confirm="{{ $confirm ?? 'Hapus data ini?' }}"
      onsubmit="return confirm(this.dataset.confirm)">
    @csrf
    @method('DELETE')

    <button type="submit" class="btn btn--sm btn--danger">
        Hapus
    </button>
</form>
