<section class="authority-panel">
    <div class="authority-panel-heading">
        <div><h2>Ownership transfer</h2>
            <p>Each confirmed change remains on chain. The source authority keeps its current status. Identifiers, URLs and metadata stay unchanged.</p>
        </div>
    </div>
    <div class="authority-panel-body">
        <dl>
            <dt>Source</dt><dd>{{ $authority->name }} · <code>{{ $authority->id }}</code></dd>
            <dt>Destination</dt><dd><code>{{ $batch->target_authority_id }}</code></dd>
            <dt>Administrative reason</dt><dd class="text-break">{{ $batch->reason }}</dd>
        </dl>
        <p aria-live="polite"><strong id="pid-count">{{ count($batch->receipts) }}</strong> of {{ count($batch->arks) }} confirmed</p>
        @if($batch->busy())
            <p class="alert alert-info">A request may still be running. Refresh to check its result. An interrupted request unlocks within 210 seconds.</p>
        @elseif($batch->complete())
            <p class="alert alert-success">All selected PIDs confirmed.</p>
        @else
            <p id="pid-notice" role="status">{{ $batch->warning ?? 'You can leave this page and resume here later. A request already sent may finish.' }}</p>
            <button type="button" class="btn btn-primary" id="pid-run" data-url="{{ route('authorities.transferStep', $authority) }}">
                {{ $batch->warning || $batch->receipts ? 'Resume transfer' : 'Start transfer' }}
            </button>
            <noscript>Enable JavaScript to run the batch.</noscript>
        @endif
    </div>
    <div class="table-responsive">
        <table class="table mb-0">
            <thead><tr><th>PID</th><th>Outcome</th><th>Transaction</th></tr></thead>
            <tbody id="pid-items">
            @foreach($batch->arks as $index => $ark)
                @php($receipt = $batch->receipts[$index] ?? null)
                <tr data-ark="{{ $ark }}">
                    <td><code>{{ $ark }}</code></td>
                    <td>
                        @if($receipt)
                            {{ $receipt['status'] === 'transferred' ? 'Transferred' : 'Already at destination' }}
                        @elseif($index === count($batch->receipts) && $batch->warning)
                            {{ $batch->busy() ? 'Awaiting confirmation' : 'Unconfirmed' }}
                        @else
                            Pending
                        @endif
                    </td>
                    <td><code class="text-break">{{ $receipt['transaction_hash'] ?? '—' }}</code></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    @if(!$batch->busy())
        <form id="pid-close" class="authority-panel-body" method="POST" action="{{ route('authorities.transferClose', $authority) }}">
            @csrf
            <input type="hidden" name="token" value="{{ $batch->token }}">
            @if(!$batch->complete())
                <label><input type="checkbox" name="confirm" value="1" required> Stop here and leave remaining PIDs unresolved. This cannot undo submitted transactions.</label>
            @else
                <input type="hidden" name="confirm" value="1">
            @endif
            <button type="submit" class="btn btn-outline-secondary">Close batch and return to inventory</button>
        </form>
    @endif
</section>
@section('js')
<script type="module">
const run = document.getElementById('pid-run');
run?.addEventListener('click', async () => {
    if (run.disabled) return;
    run.disabled = true;
    const close = document.getElementById('pid-close');
    close.hidden = true;
    const {token, _token} = close.elements;
    const rows = document.getElementById('pid-items').rows;
    const count = document.getElementById('pid-count');
    const notice = document.getElementById('pid-notice');
    // Never infer success from a lost reply. Reload the persisted result before another attempt.
    for (let i = Number(count.textContent); i < rows.length; i++) {
        const row = rows[i];
        row.cells[1].textContent = 'Awaiting confirmation';
        notice.textContent = 'Checking ' + row.dataset.ark;
        try {
            const response = await fetch(run.dataset.url, {
                method: 'POST', redirect: 'error',
                headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': _token.value},
                body: JSON.stringify({token: token.value})
            });
            if (!response.ok) throw new Error();
            const result = await response.json();
            if (result.ark !== row.dataset.ark || !result.token) throw new Error();
            if (result.status === 'unconfirmed') break;
            if (!['transferred', 'already_at_destination'].includes(result.status)) throw new Error();
            token.value = result.token;
            row.cells[1].textContent = result.status === 'transferred' ? 'Transferred' : 'Already at destination';
            row.cells[2].textContent = result.transaction_hash ?? '—';
            count.textContent = String(i + 1);
        } catch {
            row.cells[1].textContent = 'Check saved result';
            notice.textContent = 'Transfer paused. Refresh this page to check the saved result before resuming.';
            return;
        }
    }
    window.location.reload();
});
</script>
@stop
