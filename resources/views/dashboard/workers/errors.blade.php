@extends('adminlte::page')
@section('title', 'Worker Errors')
@section('content_header')<h1><i class="fas fa-exclamation-triangle mr-2"></i>Permanent worker failures</h1>@stop
@section('content')
<div class="alert alert-info">Only records that require administrative review appear here. Scheduled waits and IPFS pinning do not.</div>
<div id="summary" class="mb-3 text-muted">Loading…</div>
<div class="card card-dark"><div class="card-body">
<div class="form-row mb-3"><div class="col-md-3"><select id="stage" class="form-control"><option value="all">All stages</option><option>metadata</option><option>availability</option><option>chain</option><option>replication</option></select></div><div class="col-md-4"><input id="authority" class="form-control" placeholder="Authority ID"></div><div class="col-md-3"><input id="code" class="form-control" placeholder="Error code"></div><div class="col-md-2"><button id="apply" class="btn btn-primary">Apply filters</button></div></div>
<div class="table-responsive"><table class="table table-sm table-striped"><thead><tr><th>ARK</th><th>Public state</th><th>Stage</th><th>Code</th><th>Detail</th><th>Attempts</th><th>Updated</th><th>CIDs</th></tr></thead><tbody id="items"><tr><td colspan="8">Loading…</td></tr></tbody></table></div><div id="pages"></div>
</div></div>
@endsection
@push('js')
<script>
(() => {
    const endpoint = @json(route('workers.errors.apiData'));
    const byId = id => document.getElementById(id);
    const summary = byId('summary');
    const items = byId('items');
    const pages = byId('pages');
    const filters = new URLSearchParams({stage: 'all', page_size: 50});
    let requestId = 0;

    function message(text) {
        items.textContent = '';
        const cell = items.insertRow().insertCell();
        cell.colSpan = 8;
        cell.textContent = text;
    }

    function render(data) {
        const {page, total, total_pages} = data.pagination;
        summary.textContent = total + ' matching permanent failures (' + data.summary.total + ' overall).';
        items.textContent = '';
        for (const item of data.items) {
            const row = items.insertRow();
            for (const field of ['ark', 'public_state', 'stage', 'error_code', 'detail', 'attempts', 'updated_at']) {
                row.insertCell().textContent = item[field] ?? '—';
            }
            const cids = row.insertCell();
            cids.append(item.level1_cid ?? '—', document.createElement('br'), item.level2_cid ?? '—');
        }
        if (!data.items.length) {
            message(total ? 'No records on this page.' : 'No matching permanent failures.');
        }
        if (page > total_pages && page > 1) {
            const first = document.createElement('button');
            first.textContent = 'Return to first page';
            first.className = 'btn btn-sm btn-outline-secondary';
            first.addEventListener('click', () => load(1));
            pages.append(first);
        } else if (total_pages > 1) {
            const button = (label, target) => {
                const element = document.createElement('button');
                element.className = 'btn btn-sm btn-outline-secondary';
                element.textContent = label;
                element.disabled = target < 1 || target > total_pages;
                element.addEventListener('click', () => load(target));
                return element;
            };
            pages.append(button('Previous', page - 1), ' Page ' + page + ' of ' + total_pages + ' ', button('Next', page + 1));
        }
    }

    async function load(page) {
        const id = ++requestId;
        filters.set('page', page);
        summary.textContent = 'Loading…';
        pages.textContent = '';
        message('Loading…');
        try {
            const response = await fetch(endpoint + '?' + filters, {headers: {Accept: 'application/json'}});
            if (!response.ok) throw new Error();
            const data = await response.json();
            // An earlier request can finish after the operator applies new filters.
            if (id === requestId) render(data);
        } catch {
            if (id !== requestId) return;
            summary.textContent = 'Worker failures unavailable.';
            message('Check your filters and try again.');
        }
    }

    byId('apply').addEventListener('click', () => {
        filters.set('stage', byId('stage').value);
        for (const [field, key] of [['authority', 'authority_id'], ['code', 'error_code']]) {
            const value = byId(field).value.trim();
            if (value) filters.set(key, value);
            else filters.delete(key);
        }
        load(1);
    });
    load(1);
})();
</script>
@endpush
