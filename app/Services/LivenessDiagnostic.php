<?php

namespace App\Services;

use Illuminate\Http\Client\Response;

final class LivenessDiagnostic
{
    public const BLOCK_REQUEST = ['jsonrpc' => '2.0', 'method' => 'eth_blockNumber', 'params' => [], 'id' => 1];

    // Both pages must reject a valid-looking height from an unrelated or failed request.
    public static function blockNumber(array $body): ?string
    {
        $block = $body['result'] ?? null;
        if (array_key_exists('error', $body)
            || ($body['jsonrpc'] ?? null) !== self::BLOCK_REQUEST['jsonrpc']
            || ($body['id'] ?? null) !== self::BLOCK_REQUEST['id']
            || !is_string($block) || !preg_match('/\A0x[0-9a-f]{1,16}\z/i', $block)) {
            return null;
        }

        $height = hexdec(substr($block, 2));
        // Group decimal digits as text. Converting a large height to float can round it.
        return is_int($height) ? preg_replace('/\B(?=(\d{3})+$)/', ',', (string) $height) : null;
    }

    // Only controlled messages and validated numbers may reach the Dashboard.
    // Error bodies can include addresses, SQL statements and exception details.
    public static function evaluate(string $probe, Response $response): array
    {
        $code = $response->status();
        $body = $response->json();
        if (!is_array($body)) {
            return ['error', $code === 200 ? 'Invalid JSON response' : "HTTP $code"];
        }

        [$status, $message] = self::inspect($probe, $body);
        // Keep useful dependency failures from a 503, but never trust a
        // success payload on a redirect, a partial response or an HTTP error.
        if ($code !== 200) {
            return ['error', $code === 503 && $status === 'error' ? $message : "HTTP $code"];
        }
        return [$status, $message];
    }

    private static function inspect(string $probe, array $body): array
    {
        $status = $body['status'] ?? null;
        if (!in_array($probe, ['BLOCK_NUMBER', 'IPFS_CLUSTER_API_URL', 'STORE_API_BASE_URL'], true)
            && (!empty($body['error']) || $status === 'error')) {
            return ['error', 'Service reported an error'];
        }
        switch ($probe) {
            case 'BLOCK_NUMBER':
                if (array_key_exists('error', $body)) {
                    $code = $body['error']['code'] ?? null;
                    return ['error', is_int($code) ? "JSON-RPC error $code" : 'JSON-RPC error'];
                }
                $height = self::blockNumber($body);
                return $height === null ? ['error', 'Invalid block number response'] : ['online', "Block $height"];

            case 'LIVENESS':
                if ($status === 'DOWN') {
                    return ['error', 'Besu reports DOWN'];
                }
                return $status === 'UP' ? ['online', 'Besu is running'] : ['error', 'Invalid Besu liveness response'];

            case 'ADMIN_API_BASE_URL':
                if (($body['blockchain_connected'] ?? null) === false) {
                    return ['error', 'Blockchain disconnected'];
                }
                if (($body['blockchain_connected'] ?? null) !== true || !self::validHeight($body)
                    || !is_int($body['chain_id'] ?? null)) {
                    return ['error', 'Invalid Admin status'];
                }
                return ['online', "Chain {$body['chain_id']}, block {$body['current_block']}"];

            case 'MINTER_BASE_URL':
            case 'RESOLVER_BASE_URL':
                return self::application($body, $probe === 'MINTER_BASE_URL');

            case 'STORE_API_BASE_URL':
                return self::store($body);

            case 'IPFS_API_BASE_URL':
                if (!self::hasIdentity($body['ID'] ?? null) || !empty($body['Error'])) {
                    return ['error', 'Kubo identity unavailable'];
                }
                return ['online', 'Kubo identity returned'];

            case 'IPFS_CLUSTER_API_URL':
                if (!self::hasIdentity($body['id'] ?? null) || !empty($body['error']) || $status === 'error') {
                    return ['error', 'Cluster identity unavailable'];
                }
                if (!self::hasIdentity($body['ipfs']['id'] ?? null) || !empty($body['ipfs']['error'])) {
                    return ['error', 'Cluster cannot confirm its Kubo identity'];
                }
                return ['online', 'Cluster and Kubo identities returned'];

            default:
                return ['error', 'Unknown health check'];
        }
    }

    private static function store(array $body): array
    {
        $suffix = ($body['cached'] ?? false) === true ? ' (cached)' : '';
        if (!empty($body['duplicate_ipfs_peer_ids'])) {
            return ['error', 'Duplicate Kubo identities' . $suffix];
        }

        // Read-only and filesystem backends need not report a peer quorum.
        $visible = $body['available_cluster_peers'] ?? null;
        $minimum = $body['min_cluster_peers'] ?? null;
        if ($visible !== null || $minimum !== null) {
            if (!is_int($visible) || !is_int($minimum) || $visible < 0 || $minimum < 1) {
                return ['error', 'Invalid Cluster peer counts'];
            }
            if ($visible < $minimum) {
                return ['error', "Cluster peers visible $visible, required $minimum" . $suffix];
            }
        }
        if (($body['status'] ?? null) !== 'healthy' || ($body['backend_healthy'] ?? null) !== true || !empty($body['error'])) {
            return ['error', 'Storage backend health not confirmed' . $suffix];
        }
        return ['online', 'Backend healthy' . $suffix];
    }

    private static function hasIdentity($id): bool
    {
        return is_string($id) && trim($id) !== '';
    }

    private static function validHeight(array $body): bool
    {
        return is_int($body['current_block'] ?? null) && $body['current_block'] >= 0;
    }

    private static function application(array $body, bool $minter): array
    {
        $status = $body['status'] ?? null;
        $connected = $body['blockchain_connected'] ?? null;
        $storage = $body['metadata_storage'] ?? null;
        $database = $minter ? ($body['database'] ?? null) : 'healthy';
        $states = ['healthy', 'unhealthy'];
        if (!is_bool($connected) || !in_array($storage, $states, true) || !in_array($database, $states, true)
            || !in_array($status, ['healthy', 'degraded', 'unhealthy'], true)) {
            return ['error', 'Invalid dependency status'];
        }

        // Minter can overwrite "unhealthy" with "degraded" when storage fails
        // after the database. A failed database always takes precedence.
        $failed = [];
        if ($database !== 'healthy') {
            $failed[] = 'database';
        }
        if (!$connected || ($minter && isset($body['rpc']) && ($body['rpc']['available'] ?? null) !== true)) {
            $failed[] = 'RPC';
        }
        if ($storage !== 'healthy') {
            $failed[] = 'metadata storage';
        }
        if ($failed) {
            $severity = $database === 'healthy' && $status === 'degraded' ? 'warning' : 'error';
            return [$severity, 'Unavailable or inconsistent: ' . implode(', ', $failed)];
        }
        if ($status !== 'healthy' || !self::validHeight($body)) {
            return ['error', 'Invalid or inconsistent health response'];
        }
        return ['online', 'Dependencies healthy, block ' . $body['current_block']];
    }
}
