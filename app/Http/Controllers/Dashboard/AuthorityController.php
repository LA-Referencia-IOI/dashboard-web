<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Requests\Dashboard\AuthorityRequest;
use App\Models\Authority;
use App\Models\Naan;
use App\Models\WalletTransfer;
use App\Services\AdminAuthorityApi;
use App\Services\NaanAuthorization;
use App\Support\Ed25519PublicKey;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class AuthorityController extends Controller
{
    private const BUSY = 'The Admin wallet is busy. Wait for the current operation to finish before retrying.';
    private const LOCAL_FAILURE = 'Admin confirmed the change, but the Dashboard could not save it locally. Check the registry before any further action. Do not resend.';

    private $viewPath = 'dashboard.authority.';

    public function index()
    {
        $total = Authority::count();
        $authorities = Authority::withCount('institutions')
            ->orderBy('name')
            ->paginate(config('pagination.default'));

        return view($this->viewPath . 'index', compact('authorities', 'total'));
    }

    public function create()
    {
        $oldToken = old('creation_token');
        if (session('errors') && session('errors')->has('creation_token')) {
            $oldToken = null;
        }
        $creationToken = $oldToken ?: Crypt::encryptString(json_encode([
            'user_id' => (string) auth()->id(),
            'nonce' => (string) Str::uuid(),
        ]));
        return view($this->viewPath . 'create', compact('creationToken'));
    }

    public function store(AuthorityRequest $request, AdminAuthorityApi $api)
    {
        $data = $request->validated();
        try {
            $token = json_decode(Crypt::decryptString($data['creation_token']), true);
            if (!is_array($token) || ($token['user_id'] ?? null) !== (string) $request->user()->id
                || !Str::isUuid($token['nonce'] ?? '')) {
                throw new \RuntimeException('Invalid creation token.');
            }
        } catch (\Throwable $error) {
            throw ValidationException::withMessages([
                'creation_token' => 'Reload the New authority page before submitting.',
            ]);
        }
        $requestKey = hash('sha256', $token['user_id'] . ':' . $token['nonce']);
        unset($data['creation_token']);
        if (!empty($data['client_public_key'])) {
            $data['client_public_key'] = Ed25519PublicKey::normalize($data['client_public_key']);
        }
        $authority = Authority::where('creation_request_key', $requestKey)->first();
        if ($authority) {
            return $this->existingCreation($authority);
        }
        try {
            $authority = new Authority($data);
            $authority->creation_request_key = $requestKey;
            // The unique key arbitrates concurrent requests before any Admin API call.
            $authority->save();
        } catch (QueryException $error) {
            $authority = Authority::where('creation_request_key', $requestKey)->first();
            if (!$authority) {
                throw $error;
            }
            return $this->existingCreation($authority);
        }
        $result = $this->registerOnChain($authority, $api);
        return redirect()->route('authorities.show', $authority->id)->with($result);
    }

    private function existingCreation(Authority $authority)
    {
        return redirect()->route('authorities.show', $authority->id)->with([
            'message' => 'This creation request was already accepted. No new authority was created. Check the registration status below.',
            'code' => 'info',
        ]);
    }

    private function registerOnChain(Authority $authority, AdminAuthorityApi $api): array
    {
        try {
            $response = $api->register($authority->id, $authority->client_public_key);
            if (AdminAuthorityApi::conflict($response) === 'ADMIN_WALLET_BUSY') {
                return ['message' => self::BUSY, 'code' => 'warning'];
            }
            $record = $api->confirmedRegistration($authority->id, $response);
        } catch (ConnectionException | RuntimeException $error) {
            $record = null;
        }
        if (!$record) {
            return ['message' => 'Authority saved locally. Check its registration in Admin before retrying.', 'code' => 'warning'];
        }
        if (!$this->saveConfirmed($authority, $record)) {
            return ['message' => self::LOCAL_FAILURE, 'code' => 'danger'];
        }

        return ['message' => 'Authority registration confirmed. Check Minter access below for the current public key.', 'code' => 'success'];
    }

    private function saveConfirmed(Authority $authority, array $fields): bool
    {
        // A database error cannot undo a confirmed blockchain change.
        try {
            return $authority->fill($fields)->save();
        } catch (QueryException $error) {
            return false;
        }
    }

    public function show(Authority $authority, AdminAuthorityApi $api)
    {
        if (!auth()->user()->can('administer-dashboard')) {
            return view($this->viewPath . 'show', compact('authority'));
        }

        $authority->load('institutions', 'naans');
        $clientKeyState = ['status' => 'pending', 'public_key' => $authority->client_public_key, 'key_id' => null];
        if ($authority->wallet_address || $authority->isRegistered()) {
            $clientKeyState = ['status' => 'unavailable', 'public_key' => null, 'key_id' => null];
            try {
                $clientKeyState = $api->clientKey($authority->id) ?? $clientKeyState;
            } catch (ConnectionException | RuntimeException $error) {
                // Do not confuse an unavailable registry with an absent key.
            }
        }
        try {
            $ownership = $api->ownership($authority->id);
        } catch (ConnectionException | RuntimeException $error) {
            $ownership = null;
        }
        return view($this->viewPath . 'show', compact('authority', 'clientKeyState', 'ownership'));
    }

    public function addNaans(Authority $authority, AdminAuthorityApi $api)
    {
        // Keep old local-only links selectable. A GET never repairs historical data.
        $authorized = $api->authorizedNaans($authority->id);
        $linked = $authority->naans()->pluck('naans.id');
        $availableNaans = $authorized === null ? collect() : Naan::query()
            ->whereNotIn('id', $linked)->orWhereNotIn('naan', $authorized)->orderBy('naan')->get();

        return view($this->viewPath . 'add-naans', compact('authority', 'availableNaans', 'authorized'));
    }

    public function syncNaans(Request $request, Authority $authority, NaanAuthorization $authorization)
    {
        $data = $request->validate([
            'naans' => 'required|array|min:1',
            'naans.*' => 'required|integer|distinct|exists:naans,id',
        ]);
        $naans = Naan::findOrFail($data['naans']);
        $result = $authorization->assign($authority, $naans);

        return redirect()->route($result['success'] ? 'authorities.show' : 'authorities.addNaans', $authority->id)
            ->with(['message' => $result['message'], 'code' => $result['success'] ? 'success' : 'warning']);
    }

    public function edit(Authority $authority)
    {
        return view($this->viewPath . 'edit', compact('authority'));
    }

    public function update(AuthorityRequest $request, Authority $authority)
    {
        $authority->fill($request->validated())->save();

        return redirect()
            ->route('authorities.show', $authority->id)
            ->with(['message' => 'Authority updated successfully.', 'code' => 'success']);
    }

    public function deactivate(Request $request, Authority $authority, AdminAuthorityApi $api)
    {
        $request->validate(['confirmation' => ['required', 'in:deactivate']]);
        try {
            $response = $api->deactivate($authority->id);
            $conflict = AdminAuthorityApi::conflict($response);
            if ($conflict === 'ADMIN_WALLET_BUSY') {
                return back()->with(['message' => self::BUSY, 'code' => 'warning']);
            }
            if ($conflict === 'AUTHORITY_HAS_ASSOCIATED_PIDS') {
                return back()->with(['message' => 'Transfer the PIDs still owned by this authority before deactivation.', 'code' => 'warning']);
            }
            $confirmed = $api->deactivationConfirmed($authority->id, $response);
        } catch (ConnectionException | RuntimeException $error) {
            $confirmed = false;
        }
        if (!$confirmed) {
            return back()->with(['message' => 'Deactivation could not be confirmed. Check the authority in Admin before retrying.', 'code' => 'warning']);
        }
        if (!$this->saveConfirmed($authority, ['status' => 'disabled'])) {
            return back()->with(['message' => self::LOCAL_FAILURE, 'code' => 'danger']);
        }

        return back()->with(['message' => 'Authority is inactive. Its record and history have been retained.', 'code' => 'success']);
    }

    public function pids(Request $request, Authority $authority)
    {
        $page = max(1, (int) $request->query('page', 1));
        $ownership = null;
        try {
            $response = app(AdminAuthorityApi::class)->pids($authority->id, $page);
            if ($response->successful()) { $ownership = $response->json(); }
        } catch (\Throwable $error) {}
        $targets = Authority::where('id', '!=', $authority->id)->where('status', 'active')->orderBy('name')->get();
        return view($this->viewPath . 'pids', compact('authority', 'ownership', 'targets', 'page'));
    }

    public function transferPids(Request $request, Authority $authority)
    {
        $data = $request->validate([
            'target_authority_id' => ['nullable', 'uuid', 'required_without:external_target_authority_id'],
            'external_target_authority_id' => ['nullable', 'uuid', 'required_without:target_authority_id'],
            'arks' => ['required', 'array', 'min:1', 'max:50'],
            'arks.*' => ['required', 'string', 'max:255', 'distinct'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);
        if (!empty($data['target_authority_id']) && !empty($data['external_target_authority_id']) && $data['target_authority_id'] !== $data['external_target_authority_id']) {
            throw ValidationException::withMessages(['external_target_authority_id' => 'Choose one destination: a listed authority or an external UUID.']);
        }
        $data['target_authority_id'] = $data['target_authority_id'] ?? $data['external_target_authority_id'];
        unset($data['external_target_authority_id']);
        if ($data['target_authority_id'] === $authority->id) {
            throw ValidationException::withMessages(['target_authority_id' => 'Choose a different authority.']);
        }
        $results = [];
        $complete = true;
        foreach ($data['arks'] as $ark) {
            try {
                $response = app(AdminAuthorityApi::class)->transferOwner([
                    'ark' => $ark, 'source_authority_id' => $authority->id,
                    'target_authority_id' => $data['target_authority_id'], 'reason' => $data['reason'],
                ]);
                $ok = $response->successful() && $response->json('status') === 'complete';
                $results[] = ['ark' => $ark, 'status' => $ok ? 'complete' : 'not confirmed', 'transaction_hash' => $response->json('transaction_hash')];
                if (!$ok) { $complete = false; break; }
            } catch (\Throwable $error) {
                $results[] = ['ark' => $ark, 'status' => 'not confirmed', 'transaction_hash' => null];
                $complete = false;
                break;
            }
        }
        $redirect = redirect()->route('authorities.pids', $authority->id)->with([
            'message' => $complete ? 'Selected PIDs transferred on blockchain. Minter databases were not modified.' : 'Transfer stopped at the first unconfirmed PID. Completed transfers remain applied. Check ownership and retry the same destination to reconcile the remaining operation.',
            'code' => $complete ? 'success' : 'warning', 'transfer_results' => $results,
        ]);
        return $complete ? $redirect : $redirect->withInput($data);
    }

    public function registerAuthority(Authority $authority, AdminAuthorityApi $api)
    {
        return redirect()->back()->with($this->registerOnChain($authority, $api));
    }

    public function saveClientKey(Request $request, Authority $authority, AdminAuthorityApi $api)
    {
        $data = $request->validate([
            'client_public_key' => ['required', 'string', 'max:4096', new \App\Rules\Ed25519PublicKey],
        ]);
        $key = Ed25519PublicKey::normalize($data['client_public_key']);
        if (!$authority->wallet_address && $authority->status === 'pending') {
            $authority->client_public_key = $key;
            $authority->save();
            return redirect()->back()->with(['message' => 'Public key saved for the pending authority. Register the authority to apply it on blockchain.', 'code' => 'info']);
        }
        try {
            $response = $api->replaceClientKey($authority->id, $key);
            if (AdminAuthorityApi::conflict($response) === 'ADMIN_WALLET_BUSY') {
                return back()->withInput()->with(['message' => self::BUSY, 'code' => 'danger']);
            }
            $confirmed = $api->keyConfirmed($authority->id, $key, $response);
        } catch (ConnectionException | RuntimeException $error) {
            $confirmed = false;
        }
        if (!$confirmed) {
            return back()->withInput()->with(['message' => 'Public key change could not be confirmed. Check the current key before retrying.', 'code' => 'danger']);
        }
        if (!$this->saveConfirmed($authority, ['client_public_key' => $key])) {
            return back()->with(['message' => self::LOCAL_FAILURE, 'code' => 'danger']);
        }

        return back()->with(['message' => 'Public key confirmed on blockchain. The authority, wallet and PIDs are unchanged.', 'code' => 'success']);
    }

    public function apiData(Authority $authority, AdminAuthorityApi $api)
    {
        // Permission and balance reads can fail independently.
        $naans = $api->authorizedNaans($authority->id);
        $wallet = $api->walletBalance($authority->id);

        if ($wallet !== null && auth()->user()->can('administer-dashboard')) {
            $authority->fill($wallet)->save();
            $last = $authority->balanceHistories()->latest('id')->first();
            if (!$last || $last->balance != $wallet['balance']) {
                $authority->balanceHistories()->create(['balance' => $wallet['balance']]);
            }
        }

        return response()->json([
            'naans_count' => $naans === null ? 'Unavailable' : count($naans),
            'naans' => $naans,
            'balance' => $wallet === null ? 'Unavailable' : number_format($wallet['balance'], 4) . ' dark',
            'wallet_address' => $wallet['wallet_address'] ?? $authority->wallet_address,
        ]);
    }

    public function fund(Request $request, Authority $authority, AdminAuthorityApi $api)
    {
        $reply = function (array $payload, int $status = 200) use ($request, $authority) {
            if ($request->expectsJson()) {
                return response()->json($payload, $status);
            }
            return redirect()->route('authorities.show', $authority->id)->with([
                'message' => $payload['message'],
                'code' => $payload['success'] ? 'success' : 'danger',
            ]);
        };
        $request->validate([
            'amount' => 'required|numeric|min:0.0001'
        ]);

        if (trim((string) config('services.dark.admin_api_url')) === '') {
            return $reply(['success' => false, 'message' => 'Admin API not configured.'], 500);
        }

        $unconfirmed = [
            'success' => false,
            'message' => 'Transfer unconfirmed. Verify the transaction on chain before sending any more funds.',
        ];
        try {
            $response = $api->fund($authority->id, (float) $request->amount);
        } catch (\Exception $error) {
            return $reply($unconfirmed, 503);
        }

        // Funding always produces a transaction. Other Admin operations may
        // legitimately report success without a hash when already applied.
        $hash = AdminAuthorityApi::confirmedHash($response);
        if ($hash === null) {
            return $reply($unconfirmed, $response->failed() ? $response->status() : 502);
        }

        try {
            WalletTransfer::create([
                'authority_id' => $authority->id,
                'amount' => (float) $request->amount,
                'tx_hash' => $hash,
            ]);
        } catch (QueryException $error) {
            return $reply([
                'success' => false,
                'message' => "Transfer confirmed on chain but not recorded locally. Do not resend. Transaction $hash",
                'tx_hash' => $hash,
            ], 500);
        }

        return $reply([
            'success' => true,
            'message' => 'Successfully injected ' . $request->amount . ' dark.',
            'tx_hash' => $hash,
        ]);
    }

    public function authorizeNaan(Request $request, Authority $authority, NaanAuthorization $authorization)
    {
        $data = $request->validate(['naan' => 'required|string|max:50|exists:naans,naan']);
        $naan = Naan::where('naan', $data['naan'])->firstOrFail();
        $result = $authorization->assign($authority, [$naan]);
        if ($request->expectsJson()) {
            return response()->json(['success' => $result['success'], 'message' => $result['message']], $result['status']);
        }

        return redirect()->route($result['success'] ? 'authorities.show' : 'authorities.addNaans', $authority->id)
            ->withInput($request->only('naan'))
            ->with(['message' => $result['message'], 'code' => $result['success'] ? 'success' : 'danger']);
    }

    public function balanceHistoryData(Authority $authority)
    {
        $histories = $authority->balanceHistories()
            ->orderBy('created_at', 'asc')
            ->get();

        $labels = [];
        $data = [];

        foreach ($histories as $history) {
            $labels[] = $history->created_at->format('d/m H:i:s');
            $data[] = $history->balance;
        }

        return response()->json([
            'labels' => $labels,
            'data' => $data
        ]);
    }
}
