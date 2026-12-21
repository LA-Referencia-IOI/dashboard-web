<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Naan;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class HomeController extends Controller
{
    public function index()
    {
        // ARK and worker cards load independently. Avoid delaying sign-in
        // with requests for counters that the page no longer displays.
        return view('dashboard.home.index', [
            'countNaans' => Naan::count(),
            'blockNumber' => $this->latestBlock(),
            'explorerUrl' => trim((string) config('services.dark.block_explorer_url')),
        ]);
    }

    private function latestBlock(): string
    {
        $url = config('services.dark.rpc_url');
        if (!$url) {
            return 'Unavailable';
        }

        try {
            $response = Http::timeout(5)->post($url, [
                'jsonrpc' => '2.0',
                'method' => 'eth_blockNumber',
                'params' => [],
                'id' => 1,
            ]);
        } catch (ConnectionException $exception) {
            return 'Unavailable';
        }

        $block = $response->json('result');
        if (!$response->successful() || !is_string($block) || !preg_match('/^0x[0-9a-f]+$/iD', $block)) {
            return 'Unavailable';
        }

        return number_format(hexdec(substr($block, 2)));
    }
}
