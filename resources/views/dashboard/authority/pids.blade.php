@extends('adminlte::page')
@section('title', 'PID ownership — ' . $authority->name)
@section('css')
    @include('dashboard.authority.partials.design')
@stop
@section('content')
<div class="authority-page">
    <nav class="authority-breadcrumb">
        <a href="{{ route('authorities.index') }}">Authorities</a><span class="mx-2">/</span>
        <a href="{{ route('authorities.show', $authority) }}">{{ $authority->name }}</a><span class="mx-2">/</span>PID ownership
    </nav>
    <header class="authority-page-heading">
        <h1>PID ownership</h1>
        <p>Transfer published PIDs to an active authority authorized for their NAANs. Minter queues are neither checked nor changed.</p>
    </header>
    @if($errors->any())
        <div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    @if($batch)
        @include('dashboard.authority.partials.pid-batch')
    @elseif(!$ownership)
        <div class="alert alert-warning">Ownership inventory is unavailable. Try again before selecting PIDs.</div>
    @else
        <section class="authority-panel">
            <div class="authority-panel-heading">
                <div><h2>Associated PIDs</h2><p>{{ $ownership['on_chain_count'] }} owned on blockchain. Select up to 50 on this page.</p></div>
            </div>
            <form action="{{ route('authorities.transferPids', $authority) }}" method="POST">
                @csrf
                <div class="table-responsive">
                    <table class="table mb-0">
                        <thead><tr><th>Select</th><th>PID</th><th>Eligibility</th></tr></thead>
                        <tbody>
                        @forelse($ownership['records'] as $record)
                            <tr>
                                <td><input type="checkbox" name="arks[]" value="{{ $record['ark'] }}"
                                    @if(!$record['transferable']) disabled
                                    @elseif(in_array($record['ark'], (array) old('arks'), true)) checked @endif
                                    aria-label="Select {{ $record['ark'] }}"></td>
                                <td><code>{{ $record['ark'] }}</code></td>
                                <td>{{ $record['transferable'] ? 'Eligible' : 'Blocked' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="text-muted">No PIDs owned on blockchain on this page.</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="authority-panel-body">
                    <div class="form-group">
                        <label for="transfer-target">Destination authority</label>
                        <select id="transfer-target" name="target_authority_id" class="form-control">
                            <option value="">Choose a listed authority or enter its UUID below</option>
                            @foreach($targets as $target)
                                <option value="{{ $target->id }}" @if(old('target_authority_id') === $target->id) selected @endif>{{ $target->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="external-transfer-target">Authority UUID from another Dashboard</label>
                        <input id="external-transfer-target" name="external_target_authority_id" class="form-control"
                            value="{{ is_string(old('external_target_authority_id')) ? old('external_target_authority_id') : '' }}" placeholder="Destination authority UUID">
                    </div>
                    <div class="form-group">
                        <label for="transfer-reason">Administrative reason</label>
                        <textarea id="transfer-reason" name="reason" class="form-control" maxlength="2000" required>{{ is_string(old('reason')) ? old('reason') : '' }}</textarea>
                    </div>
                    <p class="small text-muted">Review saves the selection. Ownership changes only after you start the batch.</p>
                </div>
                <div class="authority-panel-footer">
                    <button class="btn btn-primary" type="submit">Review transfer</button>
                    <a class="btn btn-outline-secondary ml-2" href="{{ route('authorities.show', $authority) }}">Back to authority</a>
                </div>
            </form>
        </section>
        <div class="d-flex justify-content-between mb-4">
            @if($page > 1)<a href="{{ route('authorities.pids', ['authority' => $authority, 'page' => $page-1]) }}">Previous page</a>@else<span></span>@endif
            @if($page * $ownership['page_size'] < $ownership['on_chain_count'])
                <a href="{{ route('authorities.pids', ['authority' => $authority, 'page' => $page+1]) }}">Next page</a>
            @endif
        </div>
    @endif
</div>
@stop
