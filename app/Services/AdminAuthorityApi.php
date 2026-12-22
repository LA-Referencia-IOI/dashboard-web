<?php

namespace App\Services;

use App\Support\Ed25519PublicKey;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

class AdminAuthorityApi
{
    private function url(string $path): string
    {
        $base = rtrim((string) config('services.dark.admin_api_url'), '/');
        if ($base === '') {
            throw new RuntimeException('Admin API is not configured.');
        }
        return $base . '/api/v1/admin/' . $path;
    }

    // A lost response can hide a committed write. Only a read may follow it.
    private function submit(callable $send): ?Response
    {
        try {
            return $send(Http::acceptJson()->withoutRedirecting()->timeout(180));
        } catch (ConnectionException $error) {
            return null;
        }
    }

    public static function conflict(?Response $response): ?string
    {
        if (!$response || $response->status() !== 409) {
            return null;
        }
        // FastAPI conflicts use a header/detail. Core exceptions use error.
        $code = $response->header('X-DARK-Error-Code') ?: $response->json('error', $response->json('detail'));
        return is_string($code) ? $code : null;
    }

    public static function confirmedHash(?Response $response): ?string
    {
        if (!$response || !$response->ok() || $response->json('status') !== 'success') {
            return null;
        }
        $hash = $response->json('transaction_hash');
        return is_string($hash) && preg_match('/\A(?:0x)?[a-f0-9]{64}\z/i', $hash) ? $hash : null;
    }

    public function register(string $uuid, ?string $publicKey): ?Response
    {
        $payload = ['uuid' => $uuid, 'naans' => [], 'fund_amount_eth' => 0.05];
        if ($publicKey !== null) {
            $payload['client_public_key'] = $publicKey;
        }
        return $this->submit(fn ($http) => $http->post($this->url('authority'), $payload));
    }

    public function authority(string $uuid)
    {
        return Http::acceptJson()->withoutRedirecting()->timeout(5)->get($this->url('authority/' . rawurlencode($uuid)));
    }

    private function authorityRecord(string $uuid, ?Response $response): ?array
    {
        if (!$response || !$response->ok() || $response->json('uuid') !== $uuid
            || $response->json('status') === 'error' || !is_bool($response->json('active'))) {
            return null;
        }
        $wallet = $response->json('wallet_address');
        if (!is_string($wallet) || !preg_match('/\A0x[a-f0-9]{40}\z/i', $wallet)) {
            return null;
        }

        $record = ['wallet_address' => $wallet, 'status' => $response->json('active') ? 'active' : 'disabled'];
        if (self::validBalance($response->json('balance_eth'))) {
            $record['balance'] = $response->json('balance_eth');
        }
        return $record;
    }

    public function confirmedRegistration(string $uuid, ?Response $response): ?array
    {
        $record = $this->authorityRecord($uuid, $response);
        if ($record !== null) {
            return $record;
        }
        // A duplicate registration can refer to an inactive authority.
        if ($response && $response->clientError() && self::conflict($response) !== 'AUTHORITY_ALREADY_EXISTS') {
            return null;
        }
        return $this->authorityRecord($uuid, $this->authority($uuid));
    }

    public function fund(string $uuid, float $amount)
    {
        // Never follow a redirect or automatically retry a money transfer.
        return Http::acceptJson()->withoutRedirecting()->timeout(120)->post(
            $this->url('authority/' . rawurlencode($uuid) . '/fund'),
            ['amount_eth' => $amount]
        );
    }

    public function walletBalance(string $uuid): ?array
    {
        try {
            $response = Http::acceptJson()->withoutRedirecting()->timeout(5)->get(
                $this->url('authority/' . rawurlencode($uuid) . '/balance')
            );
        } catch (RuntimeException | ConnectionException $error) {
            return null;
        }

        $address = $response->json('wallet_address');
        $balance = $response->json('balance_eth');
        if (!$response->ok() || $response->json('status') === 'error' || $response->json('uuid') !== $uuid
            || !is_string($address)
            || trim($address) === '' || !self::validBalance($balance)) {
            return null;
        }
        return ['wallet_address' => $address, 'balance' => (float) $balance];
    }

    public function masterBalance(): ?float
    {
        try {
            $response = Http::acceptJson()->withoutRedirecting()->timeout(5)->get($this->url('status'));
        } catch (RuntimeException | ConnectionException $error) {
            return null;
        }

        $balance = $response->json('admin_balance_eth');
        if (!$response->ok() || $response->json('status') === 'error'
            || $response->json('blockchain_connected') !== true || !self::validBalance($balance)) {
            return null;
        }
        return (float) $balance;
    }

    public static function validBalance($value): bool
    {
        return is_numeric($value) && is_finite((float) $value) && (float) $value >= 0;
    }

    /** An unavailable registry must never be treated as an empty list. */
    public function authorizedNaans(string $uuid): ?array
    {
        try {
            $response = $this->authority($uuid);
        } catch (RuntimeException | ConnectionException $error) {
            return null;
        }
        $record = $response->object();
        if (!$response->ok() || ($record->uuid ?? null) !== $uuid || !is_array($record->naans ?? null)) {
            return null;
        }
        foreach ($record->naans as $number) {
            if (!is_string($number) || $number === '') {
                return null;
            }
        }
        return $record->naans;
    }

    public function authorizeNaan(string $uuid, string $number)
    {
        return Http::acceptJson()->withoutRedirecting()->timeout(60)->post(
            $this->url('authority/' . rawurlencode($uuid) . '/authorize-naan'),
            ['naan' => $number]
        );
    }

    public function clientKey(string $uuid): ?array
    {
        $response = Http::acceptJson()->withoutRedirecting()->timeout(5)
            ->get($this->url('authority/' . rawurlencode($uuid) . '/client-key'));
        $record = $response->json();
        if (!$response->ok() || !is_array($record) || ($record['uuid'] ?? null) !== $uuid || !is_bool($record['active'] ?? null)
            || !array_key_exists('client_public_key', $record) || ($record['status'] ?? null) === 'error') {
            return null;
        }

        $key = $record['client_public_key'];
        $fingerprint = null;
        if ($key !== null) {
            if (!is_string($key)) {
                return null;
            }
            try {
                $key = Ed25519PublicKey::normalize($key);
            } catch (InvalidArgumentException $error) {
                return null;
            }
            $fingerprint = hash('sha256', base64_decode($key, true));
        }
        if (array_key_exists('key_id', $record) && $record['key_id'] !== $fingerprint) {
            return null;
        }

        return [
            'status' => $record['active'] ? ($key ? 'registered' : 'missing') : 'inactive',
            'public_key' => $key,
            'key_id' => $fingerprint,
        ];
    }

    public function replaceClientKey(string $uuid, string $publicKey): ?Response
    {
        return $this->submit(fn ($http) => $http->put(
            $this->url('authority/' . rawurlencode($uuid) . '/client-key'),
            ['client_public_key' => $publicKey]
        ));
    }

    public function keyConfirmed(string $uuid, string $key, ?Response $response): bool
    {
        if (self::confirmedHash($response)) {
            return true;
        }
        if ($response && $response->clientError()) {
            return false;
        }
        $current = $this->clientKey($uuid);
        return $current && $current['status'] === 'registered' && $current['public_key'] === $key;
    }

    public function ownership(string $uuid): ?array
    {
        $response = Http::acceptJson()->withoutRedirecting()->timeout(30)
            ->get($this->url('authority/' . rawurlencode($uuid) . '/ownership'));
        $count = $response->json('on_chain_count');

        // A missing or contradictory count must never enable deactivation.
        if (!$response->ok() || $response->json('authority_id') !== $uuid
            || $response->json('source') !== 'blockchain' || !is_int($count) || $count < 0
            || $response->json('can_deactivate') !== ($count === 0)) {
            return null;
        }
        return $response->json();
    }

    public function pids(string $uuid, int $page = 1)
    {
        return Http::acceptJson()->timeout(180)->get($this->url('authority/' . rawurlencode($uuid) . '/pids'), ['page' => $page]);
    }

    public function deactivate(string $uuid): ?Response
    {
        return $this->submit(fn ($http) => $http->post($this->url('authority/' . rawurlencode($uuid) . '/deactivate')));
    }

    public function deactivationConfirmed(string $uuid, ?Response $response): bool
    {
        if (self::confirmedHash($response)) {
            return true;
        }
        if ($response && $response->clientError()) {
            return false;
        }
        // An already inactive authority has no new transaction hash.
        $current = $this->authorityRecord($uuid, $this->authority($uuid));
        return $current && $current['status'] === 'disabled';
    }

    public function transferOwner(array $payload)
    {
        return Http::acceptJson()->timeout(180)->post($this->url('arks/transfer-owner'), $payload);
    }
}
