<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class ArkController extends Controller
{
    public function index()
    {
        return view('dashboard.arks.index');
    }

    public function recentApiData(Request $request): JsonResponse
    {
        $limit = min(max((int) $request->query('limit', 5), 1), 100);

        return $this->adminData('recent', ['limit' => $limit]);
    }

    public function countApiData(): JsonResponse
    {
        return $this->adminData('count');
    }

    private function adminData(string $resource, array $query = []): JsonResponse
    {
        $base = rtrim((string) config('services.dark.admin_api_url'), '/');
        if ($base === '') {
            return $this->unavailable('Admin API', 503);
        }

        try {
            $response = Http::acceptJson()->withoutRedirecting()
                ->timeout($resource === 'recent' ? 30 : 15)
                ->get("$base/api/v1/arks/$resource", $query);
        } catch (ConnectionException $exception) {
            return $this->unavailable('Admin API');
        }

        if (!$response->ok()) {
            return $this->unavailable('Admin API', $response->status());
        }

        // An unavailable or malformed response must never look like an empty chain.
        $data = $response->object();
        if ($resource === 'count') {
            if (!is_int($data->count ?? null) || $data->count < 0) {
                return $this->unavailable('Admin API');
            }
        } elseif (!$this->validEvents($data->arks ?? null)) {
            return $this->unavailable('Admin API');
        }

        return response()->json($data);
    }

    private function validEvents($events): bool
    {
        if (!is_array($events)) {
            return false;
        }
        foreach ($events as $event) {
            foreach (['pid', 'naan', 'owner', 'url', 'cid'] as $field) {
                if (!is_string($event->$field ?? null)) {
                    return false;
                }
            }
        }

        return true;
    }

    public function metadataApiData(Request $request)
    {
        $pid = $request->validate(['pid' => ['required', 'string', 'max:512']])['pid'];
        $pid = ltrim($pid, '/');
        // Keep both ARK spellings and nested names. Only the Dashboard sets the query.
        if (!preg_match('~\Aark:/?[^/\s]+/\S+\z~u', $pid) || preg_match('~/(?:\.|\.\.)(?:/|$)~', $pid)) {
            return response()->json(['error' => true, 'message' => 'Invalid ARK.'], 422);
        }
        $path = 'ark:' . str_replace('%2F', '/', rawurlencode(substr($pid, 4)));

        $base = rtrim((string) config('services.dark.resolver_api_url'), '/');
        if ($base === '') {
            return $this->unavailable('Resolver', 503);
        }

        try {
            $response = Http::withoutRedirecting()->timeout(15)
                ->get("$base/api/v1/arks/$path", ['metadata' => 'original']);
        } catch (ConnectionException $exception) {
            return $this->unavailable('Resolver');
        }
        if (!$response->ok()) {
            return $this->unavailable('Resolver', $response->status());
        }

        // Deposited content may contain active markup, even when opened directly.
        return response($response->body(), 200, [
            'Content-Type' => $response->header('Content-Type') ?: 'text/plain',
            'Content-Security-Policy' => "sandbox; default-src 'none'",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function unavailable(string $service, int $status = 502): JsonResponse
    {
        return response()->json([
            'error' => true,
            'message' => "$service data unavailable.",
        ], $status >= 400 && $status <= 599 ? $status : 502);
    }
}
