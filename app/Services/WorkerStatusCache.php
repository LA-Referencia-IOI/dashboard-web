<?php

namespace App\Services;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

final class WorkerStatusCache
{
    private const FULL_TIMEOUT = 30;
    private const CACHE_SECONDS = 30;

    public static function key(string $url): string
    {
        return 'dashboard:worker-status:full:' . sha1(rtrim($url, '/'));
    }

    /** Fetch a validated, unfiltered snapshot while holding the refresh lock. */
    public static function full(string $url, bool $refresh, callable $fetch): JsonResponse
    {
        $key = self::key($url);
        $previous = Cache::get($key);
        if (!$refresh && $previous !== null) {
            return response()->json($previous['body']);
        }

        // Hold the lock beyond the HTTP deadline. A waiting refresh can reuse
        // a result published since it first looked, even if the data is identical.
        return Cache::lock($key . ':lock', self::FULL_TIMEOUT + 5)->block(5, function () use ($key, $fetch, $previous) {
            $current = Cache::get($key);
            if ($current !== null && $current['version'] !== ($previous['version'] ?? null)) {
                return response()->json($current['body']);
            }

            if ($current !== null) {
                Cache::forget($key);
            }
            $result = $fetch(self::FULL_TIMEOUT);
            if ($result->isOk()) {
                Cache::put($key, ['version' => microtime(true), 'body' => $result->getData()], self::CACHE_SECONDS);
            }
            return $result;
        });
    }

    /** Home may read the aggregate but must never trigger a full Minter check. */
    public static function permanentFailures(): ?int
    {
        $url = (string) config('services.dark.worker_status_url');
        if ($url === '') {
            return null;
        }

        try {
            $snapshot = Cache::get(self::key($url));
        } catch (\Exception $error) {
            // An optional cache must not prevent sign-in.
            return null;
        }
        $total = $snapshot['body']->errors->total ?? null;
        return is_int($total) && $total >= 0 ? $total : null;
    }
}
