@extends('adminlte::page')

@section('title', 'Dashboard')

@section('content_header')
    <h5>
        Welcome, {{ auth()->user()->name }} · {{ now()->format('d/m/Y') }}
    </h5>
@endsection

@section('content')
    @if (session('message'))
        <div class="alert alert-{{ session('code') }} alert-dismissible">
            <h4>Attention!</h4>
            <button type="button" class="close" data-dismiss="alert" aria-hidden="true">×</button>
            {{ session('message') }}
        </div>
    @endif
    <div class="row">
        <div class="col-2">
            <div class="small-box bg-purple">
            <div class="inner">
                <h3>NAANs<sup style="font-size: 20px"></sup> </h3>
                <p>{{ $countNaans }}</p>
            </div>
            <div class="icon">
                <i class="fas fa-fw fa-hashtag"></i>
            </div>
            <a href="{{route('naans.index')}}" class="small-box-footer">View <i class="fas fa-arrow-circle-right"></i></a>
            </div>
        </div>
        <div class="col-2">
            <div class="small-box bg-info">
            <div class="inner">
                <h3>Published ARKs</h3>
                <p id="arks-count-display"><i class="fas fa-spinner fa-spin"></i> Loading...</p>
            </div>
            <div class="icon">
                <i class="fas fa-fw fa-link"></i>
            </div>
            <a href="{{route('institutions.index-ark')}}" class="small-box-footer">See ARKs <i class="fas fa-arrow-circle-right"></i></a>
            </div>
        </div>
        <div class="col-2">
            <div class="small-box bg-purple">
            <div class="inner">
                <h3>Latest block</h3>

                <p>{{ $blockNumber }}</p>
            </div>
            <div class="icon">
                <i class="fas fa-fw fa-spinner"></i>
            </div>
            @if ($explorerUrl)
                <a href="{{ $explorerUrl }}" class="small-box-footer" target="_blank" rel="noopener noreferrer">
                    Block Explorer <i class="fas fa-external-link-alt"></i>
                </a>
            @endif
            </div>
        </div>
        <div class="col-2">
            <div class="small-box bg-success" id="workers-card">
            <div class="inner">
                <h3 id="workers-count"><i class="fas fa-spinner fa-spin" style="font-size:1.5rem"></i></h3>
                <p>Workers</p>
            </div>
            <div class="icon">
                <i class="fas fa-fw fa-cogs"></i>
            </div>
            <a href="{{route('workers.index')}}" class="small-box-footer">View <i class="fas fa-arrow-circle-right"></i></a>
            </div>
        </div>
        <div class="col-2">
            <div class="small-box bg-warning">
            <div class="inner">
                <h3 id="processing-count"><i class="fas fa-spinner fa-spin" style="font-size:1.5rem"></i></h3>
                <p>Status</p>
            </div>
            <div class="icon">
                <i class="fas fa-fw fa-layer-group"></i>
            </div>
            <a href="{{route('workers.index')}}" class="small-box-footer">View <i class="fas fa-arrow-circle-right"></i></a>
            </div>
        </div>
        <div class="col-2">
            <div class="small-box bg-danger">
            <div class="inner">
                <h3>Errors<sup style="font-size: 20px"></sup></h3>
                <p>Permanent failures</p>
            </div>
            <div class="icon">
                <i class="fas fa-fw  fa-wrench"></i>
            </div>
            @can('operate-dashboard')
                <a href="{{route('workers.errors')}}" class="small-box-footer">View <i class="fas fa-arrow-circle-right"></i></a>
            @endcan
            </div>
        </div>
    </div>
</div>

@endsection

@push('js')
<script>
    // Fetch Worker status
    const workerApiUrl = '{{ route("workers.apiData") }}?detail=simple';
    fetch(workerApiUrl, {headers: {Accept: 'application/json'}})
        .then(response => {
            if (!response.ok) throw new Error();
            return response.json();
        })
        .then(d => {
            const card  = document.getElementById('workers-card');
            const count = document.getElementById('workers-count');
            const proc  = document.getElementById('processing-count');

            const overallColor = { ok: 'bg-success', degraded: 'bg-warning', down: 'bg-danger' };
            card.className = 'small-box ' + (overallColor[d.overall] || 'bg-secondary');

            const workers = d.workers;
            const enabled = Object.values(workers).filter(w => w.enabled !== false);
            const alive    = enabled.filter(w => w.alive).length;
            count.textContent = `${alive}/${enabled.length} running`;
            proc.textContent = d.overall || '—';
        })
        .catch(() => {
            document.getElementById('workers-card').className = 'small-box bg-secondary';
            document.getElementById('workers-count').textContent = 'Unavailable';
            document.getElementById('processing-count').textContent = 'Unavailable';
        });

    const arkCount = document.getElementById('arks-count-display');
    fetch(@json(route('arks.api.count')))
        .then(response => {
            if (!response.ok) throw new Error('ARK count unavailable');
            return response.json();
        })
        .then(data => {
            const count = typeof data === 'number' ? data : data.count;
            arkCount.textContent = Number.isSafeInteger(count) && count >= 0
                ? new Intl.NumberFormat('en').format(count)
                : 'Unavailable';
        })
        .catch(() => { arkCount.textContent = 'Unavailable'; });
</script>
@endpush
