<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\WalletTransfer;
use App\Services\AdminAuthorityApi;

class MasterWalletController extends Controller
{
    public function index(AdminAuthorityApi $api)
    {
        // The local ledger remains useful even when Admin cannot confirm a balance.
        $transfers = WalletTransfer::with('authority:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->simplePaginate(25)
            ->withPath(route('master-wallet.index'));

        return view('dashboard.master-wallet', [
            'balance' => $api->masterBalance(),
            'transfers' => $transfers,
        ]);
    }
}
