<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Authority;
use App\Models\WalletTransfer;
use App\Services\AdminAuthorityApi;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FundingController extends Controller
{
    public function store(Request $request, Authority $authority, AdminAuthorityApi $api)
    {
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'amount' => ['required', 'numeric', 'min:0.0001'],
        ]);
        $id = strtolower($data['request_id']);
        $amount = (float) $data['amount'];
        if (!is_finite($amount)) {
            return $this->reply($request, $authority, 422, 'Invalid transfer amount.');
        }
        if (trim((string) config('services.dark.admin_api_url')) === '') {
            return $this->reply($request, $authority, 500, 'Admin API not configured.');
        }

        // Commit the unique claim before HTTP. A timeout or process exit cannot
        // safely release it because Admin may already have sent the funds.
        $orders = DB::table('wallet_funding_requests')->where('request_id', $id);
        $value = json_encode($amount);
        try {
            $orders->insert([
                'request_id' => $id, 'user_id' => $request->user()->id,
                'authority_id' => $authority->id, 'amount' => $value, 'created_at' => now(),
            ]);
        } catch (QueryException $error) {
            $order = $orders->first();
            if (!$order) {
                throw $error;
            }
            if ((int) $order->user_id !== $request->user()->id || $order->authority_id !== $authority->id
                || $order->amount !== $value) {
                return $this->reply($request, $authority, 409, 'This request ID belongs to a different transfer.');
            }
            $hash = $order->transfer_id ? WalletTransfer::whereKey($order->transfer_id)->value('tx_hash') : null;
            if ($hash) {
                return $this->reply($request, $authority, 200, "Already confirmed. No new funds sent. Transaction $hash", $hash);
            }
            return $this->reply($request, $authority, 409,
                'Transfer in progress or unconfirmed. Verify the transaction on chain before sending any more funds.');
        }

        $warning = 'Transfer unconfirmed. Verify the transaction on chain before sending any more funds.';
        try {
            $response = $api->fund($authority->id, $amount);
        } catch (\Exception $error) {
            return $this->reply($request, $authority, 503, $warning);
        }
        $hash = AdminAuthorityApi::confirmedHash($response);
        if ($hash === null) {
            return $this->reply($request, $authority, $response->failed() ? $response->status() : 502, $warning);
        }

        // Only a confirmed transfer enters the ledger. Publish its receipt and
        // the reference used by retries in the same local transaction.
        try {
            DB::transaction(function () use ($orders, $authority, $amount, $hash) {
                $transfer = WalletTransfer::create([
                    'authority_id' => $authority->id, 'amount' => $amount, 'tx_hash' => $hash,
                ]);
                $orders->update(['transfer_id' => $transfer->id]);
            });
        } catch (QueryException $error) {
            return $this->reply($request, $authority, 500,
                "Transfer confirmed on chain but not recorded locally. Do not resend. Transaction $hash", $hash);
        }
        return $this->reply($request, $authority, 200, "Successfully injected $amount dark.", $hash);
    }

    private function reply(Request $request, Authority $authority, int $status, string $message, ?string $hash = null)
    {
        $success = $status === 200;
        if ($request->expectsJson()) {
            $result = ['success' => $success, 'message' => $message];
            if ($hash !== null) {
                $result['tx_hash'] = $hash;
            }
            return response()->json($result, $status);
        }
        return redirect()->route('authorities.show', $authority)->with([
            'message' => $message, 'code' => $success ? 'success' : 'danger',
        ]);
    }
}
