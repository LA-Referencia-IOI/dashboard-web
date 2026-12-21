<div class="modal fade" id="confirm-delete" tabindex="-1" aria-labelledby="delete-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="POST">
            @csrf
            @method('DELETE')
            <div class="modal-header">
                <h5 class="modal-title" id="delete-title">Confirm deletion</h5>
            </div>
            <div class="modal-body">
                <p>Delete <strong id="delete-label"></strong>?</p>
                This action cannot be undone.
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-danger" disabled>Delete</button>
            </div>
        </form>
    </div>
</div>
