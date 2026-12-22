@extends('adminlte::page')

@section('title', 'dARK Liveness')

@section('content')
    <div class="row pt-4">
        <div class="col-12">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-2">
                <div>
                    <h1 class="h3 mb-1">dARK Liveness</h1>
                    <p class="text-muted mb-0">Read-only checks of the configured endpoints. HTTP 200 can still indicate a degraded service.</p>
                </div>
            </div>
        </div>
    </div>

    <div class="row">
        @foreach($observabilityLinks as $link)
            <div class="col-lg-4 col-md-6 mb-3">
                <div class="card card-outline card-{{ $link['color'] }} h-100 mb-0">
                    <div class="card-body d-flex flex-column">
                        <div class="d-flex align-items-center mb-3">
                            <span class="text-{{ $link['color'] }} mr-3" aria-hidden="true">
                                <i class="{{ $link['icon'] }} fa-2x"></i>
                            </span>
                            <h2 class="h5 mb-0">{{ $link['name'] }}</h2>
                        </div>
                        <p class="text-muted flex-grow-1">{{ $link['description'] }}</p>
                        @if($link['url'] !== '')
                            <a href="{{ $link['url'] }}"
                               class="btn btn-outline-{{ $link['color'] }}"
                               target="_blank"
                               rel="noopener noreferrer">
                                Open {{ $link['name'] }}
                                <i class="fas fa-external-link-alt ml-1" aria-hidden="true"></i>
                            </a>
                        @else
                            <button class="btn btn-outline-secondary" type="button" disabled>
                                Not configured
                            </button>
                        @endif
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    <div class="row">
        <div class="col-md-12">
            <div class="card mt-3">
                <div class="card-header bg-dark text-white d-flex justify-content-between align-items-center">
                    <h3 class="card-title mb-0"><i class="fas fa-heartbeat"></i> Current Status</h3>
                    <button id="checkAllBtn" class="btn btn-sm btn-light">
                        <i class="fas fa-sync-alt"></i> Refresh Status
                    </button>
                </div>
                <div class="card-body p-0 table-responsive">
                    <table class="table table-striped table-hover mb-0">
                        <thead class="thead-dark">
                            <tr>
                                <th style="width: 5%">#</th>
                                <th style="width: 15%">Service</th>
                                <th style="width: 15%">Setting</th>
                                @can('operate-dashboard')
                                    <th style="width: 30%">URL</th>
                                @endcan
                                <th style="width: 10%">Status</th>
                                <th style="width: 8%">HTTP</th>
                                <th style="width: 8%">Latency</th>
                                <th style="width: 9%">Diagnostic</th>
                            </tr>
                        </thead>
                        <tbody id="apiTableBody">
                            @foreach($apis as $env => $api)
                            <tr data-probe="{{ $env }}">
                                <td>{{ $loop->iteration }}</td>
                                <td><strong>{{ $api['name'] }}</strong></td>
                                <td><code>{{ $env }}</code></td>
                                @can('operate-dashboard')
                                    <td><small>{{ $api['url'] ?? 'Not configured' }}</small></td>
                                @endcan
                                <td data-field="status">
                                    <span class="badge badge-secondary"><i class="fas fa-question-circle"></i> Pending</span>
                                </td>
                                <td data-field="code">-</td>
                                <td data-field="time">-</td>
                                <td data-field="message">-</td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
@stop

@section('js')
<script type="module">
const refresh = document.getElementById('checkAllBtn');
const rows = Array.from(document.querySelectorAll('#apiTableBody [data-probe]'));
const badges = {
    online: ['success', 'Online'],
    warning: ['warning', 'Degraded'],
    missing: ['secondary', 'Not configured'],
    error: ['danger', 'Error'],
    offline: ['danger', 'Unreachable'],
    checking: ['info', 'Checking…'],
    unknown: ['secondary', 'Unavailable']
};

function render(row, state, message, code = '-', time = '-') {
    const badge = row.querySelector('[data-field="status"] span');
    const [color, label] = badges[state];
    badge.className = 'badge badge-' + color;
    badge.textContent = label;
    row.querySelector('[data-field="code"]').textContent = code;
    row.querySelector('[data-field="time"]').textContent = time;
    row.querySelector('[data-field="message"]').textContent = message;
}

async function checkAll() {
    if (refresh.disabled) return;
    refresh.disabled = true;
    rows.forEach(row => render(row, 'checking', ''));
    try {
        const response = await fetch(@json(route('tests.check_apis')), {
            method: 'POST', redirect: 'error',
            headers: {'Accept': 'application/json', 'X-CSRF-TOKEN': @json(csrf_token())}
        });
        if (!response.ok) throw new Error();
        const results = await response.json();
        if (!Array.isArray(results)) throw new Error();
        for (const row of rows) {
            const result = results.find(item => item?.env === row.dataset.probe);
            if (!result || !['online', 'warning', 'error', 'offline'].includes(result.status)) {
                render(row, 'unknown', 'No result for this check.');
                continue;
            }
            const missing = result.status === 'warning' && result.code === '-';
            render(row, missing ? 'missing' : result.status, result.message, result.code,
                missing ? '-' : result.time_ms + ' ms');
        }
    } catch {
        // A failed Dashboard request says nothing about the remote processes.
        rows.forEach(row => render(row, 'unknown', 'Could not load checks. Refresh the page to try again.'));
    } finally {
        refresh.disabled = false;
    }
}

refresh.addEventListener('click', checkAll);
checkAll();
</script>
@stop
