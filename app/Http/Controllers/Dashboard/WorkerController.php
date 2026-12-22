<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Services\WorkerStatusCache;
use App\Services\WorkerSummary;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class WorkerController extends Controller
{
    private const FULL_TIMEOUT = 30;
    private const CACHE_SECONDS = 30;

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
                return $this->fullStatus($url, $request->boolean('refresh'));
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

    private function fullStatus(string $url, bool $refresh): JsonResponse
    {
        $key = WorkerStatusCache::key($url);
        $previous = Cache::get($key);
        if (!$refresh && $previous !== null) {
            return response()->json($previous['body']);
        }

        // Hold the lock beyond the HTTP deadline. A waiting refresh can reuse
        // a result published since it first looked, even if the data is identical.
        return Cache::lock($key . ':lock', self::FULL_TIMEOUT + 5)->block(5, function () use ($key, $url, $previous) {
            $current = Cache::get($key);
            if ($current !== null && $current['version'] !== ($previous['version'] ?? null)) {
                return response()->json($current['body']);
            }

            if ($current !== null) {
                Cache::forget($key);
            }
            $result = $this->fetch($url, 'full', ['detail' => 'full'], self::FULL_TIMEOUT);
            if ($result->isOk()) {
                Cache::put($key, ['version' => microtime(true), 'body' => $result->getData()], self::CACHE_SECONDS);
            }
            return $result;
        });
    }

    private function fetch(string $url, string $detail, array $params, int $timeout): JsonResponse
    {
        $response = Http::acceptJson()->withoutRedirecting()->timeout($timeout)->get($url, $params);
        if (!$response->ok()) {
            return response()->json(['error' => 'Worker data unavailable.'], $response->failed() ? $response->status() : 502);
        }

        $data = $response->object();
        if (!$this->validPayload($data, $detail)) {
            return response()->json(['error' => 'Incomplete worker data.'], 502);
        }
        return response()->json($data);
    }

    private function validPayload($data, string $detail): bool
    {
        if (isset($data->error)) {
            return false;
        }
        if ($detail === 'errors') {
            $page = $data->pagination ?? null;
            return is_array($data->items ?? null)
                && is_int($data->summary->total ?? null) && $data->summary->total >= 0
                && is_int($page->page ?? null) && $page->page > 0
                && is_int($page->total ?? null) && $page->total >= 0
                && is_int($page->total_pages ?? null) && $page->total_pages >= 0
                && ($page->total === 0) === ($page->total_pages === 0)
                && ($page->page > $page->total_pages) === empty($data->items);
        }

        if (!in_array($data->overall ?? null, ['ok', 'degraded', 'down'], true)
            || !is_object($data->workers ?? null) || !(array) $data->workers) {
            return false;
        }
        $workload = $detail === 'workload' || $detail === 'full';
        foreach ($data->workers as $name => $worker) {
            if (!is_bool($worker->alive ?? null) || !is_string($worker->process_state ?? null)
                || ($workload && !is_int($data->workload->{$name}->failed ?? null))) {
                return false;
            }
        }
        if ($workload && (!is_int($data->errors->total ?? null) || $data->errors->total < 0)) {
            return false;
        }
        if ($detail === 'infrastructure' || $detail === 'full') {
            return is_bool($data->infrastructure->rpc->available ?? null)
                && is_bool($data->infrastructure->storage->available ?? null);
        }
        return true;
    }
}
