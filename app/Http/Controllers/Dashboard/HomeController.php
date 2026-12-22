<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Naan;
use App\Services\LivenessDiagnostic;
use App\Services\WorkerStatusCache;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class HomeController extends Controller
{
    public function index()
    {
        return view('dashboard.home.index', [
            'countNaans' => Naan::count(),
            'permanentFailures' => WorkerStatusCache::permanentFailures(),
            'blockNumber' => $this->latestBlock(),
            'explorerUrl' => trim((string) config('services.dark.block_explorer_url')),
        ]);
    }

    private function latestBlock(): string
    {
        $url = rtrim(trim((string) config('services.dark.rpc_url')), '/');
        if ($url === '') {
            return 'Unavailable';
        }

        try {
            $response = Http::timeout(5)->withoutRedirecting()->post($url, LivenessDiagnostic::BLOCK_REQUEST);
        } catch (ConnectionException $exception) {
            return 'Unavailable';
        }

        $body = $response->json();
        $height = $response->ok() && is_array($body) ? LivenessDiagnostic::blockNumber($body) : null;
        return $height ?? 'Unavailable';
    }
}
