<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

final class WorkerStatusCache
{
    public static function key(string $url): string
    {
        return 'dashboard:worker-status:full:' . sha1(rtrim($url, '/'));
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
