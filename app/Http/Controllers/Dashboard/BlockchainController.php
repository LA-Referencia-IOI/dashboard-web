<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Http\Requests\Dashboard\BlockchainRequest;
use App\Services\AdminAuthorityApi;
use App\Models\Blockchain;
use App\Models\MasterBalanceHistory;
use App\Models\WalletTransfer;

class BlockchainController extends Controller
{
    private $viewPath = 'dashboard.blockchain.';

    public function index(Request $request)
    {
        $blockchains = Blockchain::orderBy('type')->paginate(config('pagination.default'));
        
        // Fetch all wallet transfers for the ledger
        $transfers = WalletTransfer::with('authority')->orderBy('created_at', 'desc')->get();

        return view($this->viewPath . 'index', compact('blockchains', 'transfers'));
    }

    public function masterWalletData(AdminAuthorityApi $api)
    {
        $currentBalance = $api->masterBalance();
        if ($currentBalance !== null) {
            $last = MasterBalanceHistory::latest('id')->first();
            if (!$last || $last->balance != $currentBalance) {
                MasterBalanceHistory::create(['balance' => $currentBalance]);
            }
        }

        // Keep real historical samples visible even if the live read failed.
        $histories = MasterBalanceHistory::orderBy('id')->get();
        return response()->json([
            'labels' => $histories->map(fn ($row) => $row->created_at->format('d/m H:i:s')),
            'data' => $histories->pluck('balance'),
            'current_balance' => $currentBalance === null ? 'Unavailable' : number_format($currentBalance, 4) . ' dark',
        ]);
    }

    public function create()
    {
       
        return view($this->viewPath . 'create');
    }

    public function store(BlockchainRequest $request)
    {
        $blockchain = Blockchain::create($request->all());

        if ($blockchain) {
            return redirect()
                ->route('blockchains.index')
                ->with(['message' => 'Successfully registered.', 'code' => 'success']);
        } else {
            return redirect()
                ->route('blockchain.create')
                ->with(['message' => 'Error when registering. Try again!', 'code' => 'danger']);
        }
    }

    public function edit(Blockchain $blockchain)
    {
       
        return view($this->viewPath . 'edit', ['blockchain' => $blockchain]);
    }

    public function update(BlockchainRequest $request, Blockchain $blockchain)
    {
        $data = [];

        $data = $request->all();

        $blockchain->fill($data)->update();

        if ($blockchain) {
            return redirect()
                ->route('blockchains.index')
                ->with(['message' => 'Editing completed successfully.', 'code' => 'success']);
        } else {
            return redirect()
                ->route('blockchain.create')
                ->with(['message' => 'Error when editing. Try again!', 'code' => 'danger']);
        }
    }

    
    public function destroy(Blockchain $blockchain)
    {

        $blockchain->delete();

        if ($blockchain) {
            return redirect()
                ->route('blockchains.index')
                ->with(['message' => 'Deletion action completed successfully.', 'code' => 'success']);
        } else {
            return redirect()
                ->route('blockchains.index')
                ->with(['message' => 'Error deleting. Try again!', 'code' => 'danger']);
        }
    }

    

    

}
