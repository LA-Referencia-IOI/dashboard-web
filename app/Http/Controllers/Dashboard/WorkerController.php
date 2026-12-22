<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Services\WorkerStatusCache;
use App\Services\WorkerSummary;
use App\Services\WorkerStatusValidator;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class WorkerController extends Controller
{
    public function index()
    {
        return view('dashboard.workers.index');
    }

    public function errorsPage()
    {
        return view('dashboard.workers.errors');
    }

    public function apiData(Request $request)
    {
        $detail = $request->query('detail', 'simple');
        if (!in_array($detail, ['simple', 'workload', 'infrastructure', 'full'], true)) {
            return response()->json(['error' => 'Invalid status detail'], 422);
        }

        // Filter after the shared cache, including on refresh and lock contention.
        // Never cache a role-specific response under the shared Minter key.
        $result = $this->query($request, $detail);
        if ($result->isOk() && !optional($request->user())->can('operate-dashboard')) {
            $result = response()->json(WorkerSummary::forViewer($result->getData()));
        }
        return $result->header('Cache-Control', 'private, no-store');
    }

    public function errors(Request $request)
    {
        return $this->query($request, 'errors');
    }

    private function query(Request $request, string $detail): JsonResponse
    {
        $url = rtrim((string) config('services.dark.worker_status_url'), '/');
        if ($url === '' || ($detail === 'errors' && !preg_match('~/status$~', $url))) {
            return response()->json(['error' => 'Worker monitoring is not configured.'], 500);
        }

        try {
            if ($detail === 'full') {
                return WorkerStatusCache::full(
                    $url,
                    $request->boolean('refresh'),
                    fn (int $timeout) => $this->fetch($url, 'full', ['detail' => 'full'], $timeout)
                );
            }
            if ($detail === 'errors') {
                $filters = $request->only(['stage', 'authority_id', 'error_code', 'page', 'page_size']);
                return $this->fetch(preg_replace('~/status$~', '/errors', $url), $detail, $filters, 15);
            }

            return $detail === 'simple'
                ? $this->fetch($url, $detail, [], 10)
                : $this->fetch($url, $detail, ['detail' => $detail], 15);
        } catch (LockTimeoutException $error) {
            return response()->json(['error' => 'Worker status refresh is still in progress.'], 503);
        } catch (\Exception $error) {
            // HTTP and cache exceptions can include internal addresses or paths.
            return response()->json(['error' => 'Worker monitoring is unavailable.'], 503);
        }
    }

    private function fetch(string $url, string $detail, array $params, int $timeout): JsonResponse
    {
        $response = Http::acceptJson()->withoutRedirecting()->timeout($timeout)->get($url, $params);
        if (!$response->ok()) {
            return response()->json(['error' => 'Worker data unavailable.'], $response->failed() ? $response->status() : 502);
        }

        $data = $response->object();
        if (!WorkerStatusValidator::valid($data, $detail)) {
            return response()->json(['error' => 'Incomplete worker data.'], 502);
        }
        return response()->json($data);
    }
}
