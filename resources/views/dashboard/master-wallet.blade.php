@extends('adminlte::page')

@section('title', 'Master Wallet')

@section('content_header')
    <h1>Master Wallet</h1>
@stop

@section('content')
    <div class="info-box">
        <span class="info-box-icon bg-primary"><i class="fas fa-wallet"></i></span>
        <div class="info-box-content">
            <span class="info-box-text">Current balance</span>
            <span class="info-box-number">{{ $balance === null ? 'Unavailable' : number_format($balance, 4) . ' dark' }}</span>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <h2 class="h5">Transfers to authorities</h2>
            <p class="mb-0">Only transfers recorded by this Dashboard are listed.</p>
        </div>
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th scope="col">Date ({{ config('app.timezone') }})</th>
                        <th scope="col">Authority</th>
                        <th scope="col" class="text-right">Sent (dark)</th>
                        <th scope="col">Transaction hash</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($transfers as $transfer)
                        <tr>
                            <td class="text-nowrap">{{ optional($transfer->created_at)->format('Y-m-d H:i:s') ?? '—' }}</td>
                            <td>{{ $transfer->authority->name ?? 'Unknown authority' }}</td>
                            <td class="text-right">{{ $transfer->amount }}</td>
                            <td class="text-break">
                                @if ($transfer->tx_hash === 'registration-funding')
                                    Initial funding
                                @else
                                    <code>{{ $transfer->tx_hash ?: '—' }}</code>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td class="text-center text-muted py-4" colspan="4">No transfers recorded.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($transfers->hasPages())
            <div class="card-footer">{{ $transfers->links('pagination::simple-bootstrap-4') }}</div>
        @endif
    </div>
@stop
