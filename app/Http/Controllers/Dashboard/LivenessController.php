<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class LivenessController extends Controller
{
    // The page and the checks share one list. Only these two read operations
    // require POST. The browser never supplies a method, URL or request body.
    private function probes(): array
    {
        return [
            'BLOCK_NUMBER' => [
                'name' => 'Block Number',
                'url' => config('services.dark.rpc_url'),
                'body' => ['jsonrpc' => '2.0', 'method' => 'eth_blockNumber', 'params' => [], 'id' => 1],
            ],
            'LIVENESS' => ['name' => 'Liveness', 'url' => config('services.dark.liveness_url')],
            'ADMIN_API_BASE_URL' => [
                'name' => 'Admin API', 'url' => config('services.dark.admin_api_url'), 'path' => '/api/v1/admin/status',
            ],
            'MINTER_BASE_URL' => ['name' => 'Minter API', 'url' => config('services.dark.minter_api_url'), 'path' => '/health'],
            'RESOLVER_BASE_URL' => ['name' => 'Resolver API', 'url' => config('services.dark.resolver_api_url'), 'path' => '/health'],
            'STORE_API_BASE_URL' => ['name' => 'Store API', 'url' => config('services.dark.store_api_url'), 'path' => '/health'],
            'IPFS_API_BASE_URL' => [
                'name' => 'IPFS API', 'url' => config('services.dark.ipfs_api_url'), 'path' => '/api/v0/id', 'body' => [],
            ],
            'IPFS_CLUSTER_API_URL' => ['name' => 'IPFS Cluster API', 'url' => config('services.dark.cluster_api_url'), 'path' => '/id'],
        ];
    }

    public function apiHealth()
    {
        $apis = $this->probes();
        $canOperate = auth()->user()->can('operate-dashboard');

        $observabilityLinks = [
            [
                'name' => 'Grafana',
                'description' => 'Dashboards, history and infrastructure metrics.',
                'url' => trim((string) config('services.dark.grafana_url')),
                'icon' => 'fas fa-chart-line',
                'color' => 'warning',
                'operator_only' => true,
            ],
            [
                'name' => 'Prometheus',
                'description' => 'Metrics queries, scrape targets and active alerts.',
                'url' => trim((string) config('services.dark.prometheus_url')),
                'icon' => 'fas fa-fire-alt',
                'color' => 'danger',
                'operator_only' => true,
            ],
            [
                'name' => 'Block Explorer',
                'description' => 'Inspect blocks, transactions and blockchain activity.',
                'url' => trim((string) config('services.dark.block_explorer_url')),
                'icon' => 'fas fa-cubes',
                'color' => 'info',
                'operator_only' => false,
            ],
        ];

        $observabilityLinks = array_values(array_filter(
            $observabilityLinks,
            function ($link) use ($canOperate) {
                return !$link['operator_only'] || $canOperate;
            }
        ));

        return view('dashboard.liveness', compact('apis', 'observabilityLinks'));
    }

    public function checkApis(Request $request)
    {
        $results = [];
        foreach ($this->probes() as $envKey => $probe) {
            $baseUrl = rtrim((string) $probe['url'], '/');
            $url = $baseUrl . ($probe['path'] ?? '');

            if (empty($baseUrl)) {
                $results[] = [
                    'env'     => $envKey,
                    'url'     => 'Not configured',
                    'status'  => 'warning',
                    'code'    => '-',
                    'message' => 'Variable not set in .env',
                    'time_ms' => 0,
                ];
                continue;
            }

            try {
                $start = microtime(true);

                $client = Http::timeout(15)->withoutRedirecting();
                $res = isset($probe['body'])
                    ? $client->post($url, $probe['body'])
                    : $client->get($url);

                $elapsed = round((microtime(true) - $start) * 1000);

                $results[] = [
                    'env'     => $envKey,
                    'url'     => $url,
                    'status'  => $res->successful() ? 'online' : 'error',
                    'code'    => $res->status(),
                    'message' => $res->successful() ? 'OK' : substr($res->body(), 0, 120),
                    'time_ms' => $elapsed,
                ];
            } catch (\Exception $e) {
                $elapsed = round((microtime(true) - $start) * 1000);
                $results[] = [
                    'env'     => $envKey,
                    'url'     => $url,
                    'status'  => 'offline',
                    'code'    => '-',
                    'message' => substr($e->getMessage(), 0, 120),
                    'time_ms' => $elapsed,
                ];
            }
        }

        if (!$request->user()->can('operate-dashboard')) {
            foreach ($results as $i => $result) {
                unset($results[$i]['url']);
                if (in_array($result['status'], ['offline', 'error'], true)) {
                    $results[$i]['message'] = 'Health check failed';
                }
            }
        }

        return response()->json($results);
    }

    public function updateApiUrl(Request $request)
    {
        $request->validate([
            'env_key' => 'required|string',
            'url'     => 'required|string',
        ]);

        $envKey = $request->input('env_key');
        $newUrl = $request->input('url');

        $allowedKeys = [
            'CREATE_WALLET', 'BLOCK_NUMBER', 'LIVENESS',
            'ADMIN_API_BASE_URL', 'MINTER_BASE_URL', 'RESOLVER_BASE_URL',
            'STORE_API_BASE_URL', 'IPFS_API_BASE_URL', 'IPFS_CLUSTER_API_URL',
        ];

        if (!in_array($envKey, $allowedKeys)) {
            return response()->json(['success' => false, 'message' => 'Invalid env key.'], 400);
        }

        $envPath = base_path('.env');
        $envContent = file_get_contents($envPath);

        $pattern = '/^' . preg_quote($envKey, '/') . '=.*/m';

        if (preg_match($pattern, $envContent)) {
            $envContent = preg_replace($pattern, $envKey . '="' . $newUrl . '"', $envContent);
        } else {
            $envContent .= "\n" . $envKey . '="' . $newUrl . '"';
        }

        file_put_contents($envPath, $envContent);

        return response()->json(['success' => true, 'message' => 'URL updated successfully.']);
    }
}
