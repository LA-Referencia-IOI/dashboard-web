<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Services\LivenessDiagnostic;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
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
            'LIVENESS' => ['name' => 'Besu liveness', 'url' => config('services.dark.liveness_url')],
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
        $canOperate = $request->user()->can('operate-dashboard');
        foreach ($this->probes() as $key => $probe) {
            $base = rtrim(trim((string) $probe['url']), '/');
            $url = $base === '' ? '' : $base . ($probe['path'] ?? '');
            $result = $this->check($key, $url, $probe['body'] ?? null);
            if ($canOperate) {
                $result['url'] = $url === '' ? 'Not configured' : $url;
            } elseif ($url !== '' && $result['status'] !== 'online') {
                $result['message'] = $result['status'] === 'warning' ? 'Service degraded' : 'Health check failed';
            }
            $results[] = ['env' => $key] + $result;
        }
        return response()->json($results);
    }

    private function check(string $key, string $url, ?array $body): array
    {
        if ($url === '') {
            return ['status' => 'warning', 'code' => '-', 'message' => 'Service URL not configured', 'time_ms' => 0];
        }

        $start = microtime(true);
        $code = '-';
        try {
            $client = Http::timeout(15)->withoutRedirecting();
            $response = $body === null ? $client->get($url) : $client->post($url, $body);
            $code = $response->status();
            [$status, $message] = LivenessDiagnostic::evaluate($key, $response);
        } catch (ConnectionException $error) {
            $status = 'offline';
            $cause = $error->getPrevious();
            $errno = $cause instanceof ConnectException ? ($cause->getHandlerContext()['errno'] ?? null) : null;
            $message = defined('CURLE_OPERATION_TIMEDOUT') && $errno === CURLE_OPERATION_TIMEDOUT
                ? 'Request timed out' : 'Connection failed';
        } catch (\Exception $error) {
            $status = 'error';
            $message = 'Could not complete the check';
        }
        return [
            'status' => $status, 'code' => $code, 'message' => $message,
            'time_ms' => round((microtime(true) - $start) * 1000),
        ];
    }
}
