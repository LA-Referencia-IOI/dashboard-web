@extends('adminlte::page')

@section('content')
    <div class="card">
        <div class="card-header">
            <h4>Recent ARK publications</h4>
            <p class="mb-0">The table shows up to five recent ARKs with their owner, target and L1 CID at creation.
                Open the original L2 to see the metadata currently referenced by the ARK.</p>
        </div>
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="thead-light">
                    <tr>
                        <th>ARK</th>
                        <th>NAAN</th>
                        <th>Owner</th>
                        <th>Target</th>
                        <th>L1 CID</th>
                        <th>Current metadata</th>
                    </tr>
                </thead>
                <tbody id="arks-table-body">
                    <tr><td colspan="6" class="text-center py-4">Loading recent ARKs...</td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Metadata Modal -->
    <div class="modal fade" id="metadataModal" tabindex="-1" role="dialog" aria-labelledby="metadataModalLabel" aria-hidden="true">
      <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title" id="metadataModalLabel">ARK Metadata</h5>
            <button type="button" class="close" data-dismiss="modal" aria-label="Close">
              <span aria-hidden="true">&times;</span>
            </button>
          </div>
          <div class="modal-body" style="max-height: 60vh; overflow-y: auto;">
            <pre id="metadataContent" class="bg-light p-2"></pre>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button>
          </div>
        </div>
      </div>
    </div>
@stop

@push('js')
<script type="module">
    const tableBody = document.getElementById('arks-table-body');
    const recentUrl = @json(route('arks.api.recent'));
    const metadataUrl = @json(route('arks.api.metadata'));
    const headers = {Accept: 'application/json'};
    let latestRequest = 0;

    function tableMessage(message) {
        tableBody.replaceChildren();
        const cell = tableBody.insertRow().insertCell();
        cell.colSpan = 6;
        cell.className = 'text-center py-4';
        cell.textContent = message;
    }

    function identifier(cell, value) {
        cell.title = value;
        cell.textContent = value.length > 18 ? value.slice(0, 9) + '…' + value.slice(-6) : value || '—';
    }

    function targetLink(cell, url) {
        cell.textContent = '—';
        let target;
        try {
            target = new URL(url);
        } catch {
            return;
        }
        if (!['https:', 'http:'].includes(target.protocol)) return;
        const link = document.createElement('a');
        link.href = target.href;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        link.title = url;
        link.textContent = target.hostname;
        cell.replaceChildren(link);
    }

    function renderEvent(ark) {
        const row = tableBody.insertRow();
        row.insertCell().textContent = ark.pid;
        row.insertCell().textContent = ark.naan;
        identifier(row.insertCell(), ark.owner);
        targetLink(row.insertCell(), ark.url);
        identifier(row.insertCell(), ark.cid);
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-sm btn-outline-primary';
        button.textContent = 'Original L2';
        button.addEventListener('click', () => showMetadata(ark.pid));
        row.insertCell().append(button);
    }

    async function showMetadata(pid) {
        const request = ++latestRequest;
        const content = document.getElementById('metadataContent');
        document.getElementById('metadataModalLabel').textContent = 'Original metadata for ' + pid;
        content.textContent = 'Loading metadata...';
        $('#metadataModal').modal('show');

        let text;
        try {
            const response = await fetch(metadataUrl + '?pid=' + encodeURIComponent(pid), {headers});
            if (response.status === 404) {
                text = 'Original metadata not found for this ARK.';
            } else {
                if (!response.ok) throw new Error();
                text = await response.text();
            }
        } catch {
            text = 'Unable to load original metadata. Please try again.';
        }
        // A slow reply for a previous ARK must not replace the current selection.
        if (request === latestRequest) content.textContent = text;
    }

    async function loadRecentArks() {
        try {
            const response = await fetch(recentUrl + '?limit=5', {headers});
            if (!response.ok) throw new Error();
            const {arks} = await response.json();
            if (arks.length === 0) return tableMessage('No recent ARK creation events found.');
            tableBody.replaceChildren();
            arks.forEach(renderEvent);
        } catch {
            tableMessage('Recent ARKs unavailable. Please try again.');
        }
    }

    loadRecentArks();
</script>
@endpush
