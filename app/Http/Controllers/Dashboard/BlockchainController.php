<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Http\Requests\Dashboard\BlockchainRequest;
use App\Services\AdminAuthorityApi;
use App\Models\Blockchain;
use App\Models\MasterBalanceHistory;
use App\Models\WalletTransfer;
use Illuminate\Support\Facades\Http;
use Carbon\Carbon;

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

    public function showLogs()
    {

        return view($this->viewPath .'monitor');
    }

    public function fetchLogs()
    {
        $apiUrl = "http://api-01.dark-pid.net/monitor-logs";

        try {
            $response = Http::get($apiUrl);
            if ($response->failed()) {
                die("Error fetching logs from API: " . $response->status());
            }

            $logs = $response->body();

            $logsArray = explode("\n", trim($logs));
            if (empty($logsArray)) {
                return 'No logs found or empty response from API.';
            }

            $logHtml = '';
            foreach ($logsArray as $line) {
                $logHtml .= '<div class="log-line">' . htmlspecialchars($line) . '</div>';
            }

            return $logHtml;

        } catch (\Exception $e) {
            die("Error fetching logs from API: " . $e->getMessage());
        }
    }

    public function backup()
    {
        $apiUrl = "http://api-01.dark-pid.net/backup-bc";
        $pathQuerry = "?path=/home/ubuntu/backup-darkpid"; 

        $endpoint = $apiUrl.$pathQuerry;
        // dd($endpoint);

        try {
    
            $response = Http::get($endpoint);
            // checking the request
            if ($response->failed()) {
                die("Error fetching logs from API: " . $response->status());
            }

            $resp = $response->json();

            $totalFiles = $resp["totalFiles"];

            $lastModified = $resp["lastModified"];

            $lastModified = Carbon::parse($lastModified);

            $lastModified = $lastModified->format('F d, Y H:i:s') . ' UTC+0'; 

            $folderSizeMB = $resp["folderSizeMB"];

            $folderSizeGB = $folderSizeMB / 1024;

            $folderSizeMB = number_format($folderSizeGB, 2);
                
        } catch (\Exception $e) {
            // die("Error fetching logs from API: " . $e->getMessage());
            $totalFiles = 'undefined';

            $lastModified = 'undefined';

            $folderSizeMB = 'undefined';
        }

        return view($this->viewPath .'backup', compact('totalFiles', 'lastModified', 'folderSizeMB'));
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
