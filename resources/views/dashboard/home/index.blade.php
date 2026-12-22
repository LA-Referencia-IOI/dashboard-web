@extends('adminlte::page')

@section('title', 'Dashboard')

@section('content_header')
    <h1 class="h3 mb-1">Welcome, {{ auth()->user()->name }}</h1>
    <p class="text-muted mb-0">{{ now()->format('d M Y') }}</p>
@endsection

@section('content')
    @if (session('message'))
        <div class="alert alert-{{ session('code') }} alert-dismissible">
            <h4>Attention!</h4>
            <button type="button" class="close" data-dismiss="alert" aria-label="Close">×</button>
            {{ session('message') }}
        </div>
    @endif
    <div class="row">
        <div class="col-md-6 col-lg-4 mb-3">
            <div class="card card-outline card-primary h-100 mb-0">
                <div class="card-body">
                    <h2 class="h5">NAANs</h2>
                    <p class="h3">{{ number_format($countNaans) }}</p>
                    <a href="{{ route('naans.index') }}">View NAANs</a>
                </div>
            </div>
        </div>
        <div class="col-md-6 col-lg-4 mb-3">
            <div class="card card-outline card-primary h-100 mb-0">
                <div class="card-body">
                    <h2 class="h5">Published ARKs</h2>
                    <p class="h3" id="arks-count-display" aria-live="polite">Loading…</p>
                    <a href="{{ route('arks.index') }}">See ARKs</a>
                </div>
            </div>
        </div>
        <div class="col-md-6 col-lg-4 mb-3">
            <div class="card card-outline card-primary h-100 mb-0">
                <div class="card-body">
                    <h2 class="h5">Latest block</h2>
                    <p class="h3 text-break">{{ $blockNumber }}</p>
                    @if ($explorerUrl)
                        <a href="{{ $explorerUrl }}" target="_blank" rel="noopener noreferrer">
                            Block Explorer <i class="fas fa-external-link-alt" aria-hidden="true"></i>
                        </a>
                    @endif
                </div>
            </div>
        </div>
        <div class="col-md-6 col-lg-4 mb-3">
            <div class="card card-outline card-secondary h-100 mb-0">
                <div class="card-body">
                    <h2 class="h5">Enabled workers alive</h2>
                    <p class="h3" id="workers-count" aria-live="polite">Loading…</p>
                    <a href="{{ route('workers.index') }}">View workers</a>
                </div>
            </div>
        </div>
        <div class="col-md-6 col-lg-4 mb-3">
            <div class="card card-outline card-secondary h-100 mb-0" id="workers-card">
                <div class="card-body">
                    <h2 class="h5">Worker status</h2>
                    <p class="h3" id="processing-count" aria-live="polite">Loading…</p>
                    <a href="{{ route('workers.index') }}">View worker status</a>
                </div>
            </div>
        </div>
        <div class="col-md-6 col-lg-4 mb-3">
            <div class="card card-outline card-{{ is_null($permanentFailures) ? 'secondary' : ($permanentFailures ? 'danger' : 'success') }} h-100 mb-0">
                <div class="card-body">
                    <h2 class="h5">Permanent failures</h2>
                    @if (is_null($permanentFailures))
                        <p class="h3">Not checked</p>
                        <a href="{{ route('workers.index') }}">Check workers</a>
                    @else
                        <p class="h3">{{ number_format($permanentFailures) }}</p>
                        <span class="text-muted">Workers snapshot · </span>
                        @can('operate-dashboard')
                            <a href="{{ route('workers.errors') }}">View failures</a>
                        @else
                            <a href="{{ route('workers.index') }}">View workers</a>
                        @endcan
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection

@push('js')
<script>
    async function readSummary(url) {
        const response = await fetch(url, {redirect: 'error', headers: {Accept: 'application/json'}});
        if (!response.ok) throw new Error();
        return response.json();
    }

    const workerCount = document.getElementById('workers-count');
    const workerStatus = document.getElementById('processing-count');
    const workerStates = {
        ok: ['success', 'Healthy'],
        degraded: ['warning', 'Degraded'],
        down: ['danger', 'Down'],
    };

    // Heartbeats include sleeping workers. Minter reports the overall status separately.
    readSummary('{{ route("workers.apiData") }}?detail=simple')
        .then(data => {
            const workers = Object.values(data.workers);
            if (!workers.length || !workerStates[data.overall]) throw new Error();
            const enabled = workers.filter(worker => worker.enabled !== false);
            const [color, label] = enabled.length ? workerStates[data.overall] : ['secondary', 'Disabled'];
            workerCount.textContent = enabled.length
                ? enabled.filter(worker => worker.alive).length + ' / ' + enabled.length
                : 'None enabled';
            workerStatus.textContent = label;
            document.getElementById('workers-card').className = 'card card-outline card-' + color + ' h-100 mb-0';
        })
        .catch(() => {
            workerCount.textContent = 'Unavailable';
            workerStatus.textContent = 'Unavailable';
        });

    const arkCount = document.getElementById('arks-count-display');
    readSummary(@json(route('arks.api.count')))
        .then(data => {
            const count = typeof data === 'number' ? data : data.count;
            arkCount.textContent = Number.isSafeInteger(count) && count >= 0
                ? new Intl.NumberFormat('en').format(count)
                : 'Unavailable';
        })
        .catch(() => { arkCount.textContent = 'Unavailable'; });
</script>
@endpush
