<?php

namespace App\Services;

use App\Support\Ed25519PublicKey;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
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

    private function authorityUrl(string $uuid, string $action = ''): string
    {
        $path = 'authority/' . rawurlencode($uuid);
        return $this->url($action === '' ? $path : $path . '/' . $action);
    }

    // Each operation keeps its own deadline. Never redirect or replay a write.
    private function request(int $seconds): PendingRequest
    {
        return Http::acceptJson()->withoutRedirecting()->timeout($seconds);
    }

    // A lost response can hide a committed write. Only a read may follow it.
    private function submit(callable $send): ?Response
    {
        try {
            return $send($this->request(180));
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
        return self::transactionHash($response->json('transaction_hash'));
    }

    private static function transactionHash($hash): ?string
    {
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

    public function authority(string $uuid): Response
    {
        return $this->request(5)->get($this->authorityUrl($uuid));
    }

    private static function validWalletAddress($address): bool
    {
        return is_string($address) && preg_match('/\A0x[a-f0-9]{40}\z/i', $address);
    }

    private function authorityRecord(string $uuid, ?Response $response): ?array
    {
        if (!$response || !$response->ok() || $response->json('uuid') !== $uuid
            || $response->json('status') === 'error' || !is_bool($response->json('active'))) {
            return null;
        }
        $wallet = $response->json('wallet_address');
        if (!self::validWalletAddress($wallet)) {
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

    public function fund(string $uuid, float $amount): Response
    {
        return $this->request(120)->post(
            $this->authorityUrl($uuid, 'fund'),
            ['amount_eth' => $amount]
        );
    }

    public function masterBalance(): ?float
    {
        try {
            $response = $this->request(5)->get($this->url('status'));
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

    /** Admin returns the wallet and permissions together. Never mix snapshots from two reads. */
    public function overview(string $uuid): array
    {
        $unavailable = ['naans' => null, 'wallet_address' => null, 'balance' => null];
        try {
            $response = $this->authority($uuid);
        } catch (RuntimeException | ConnectionException $error) {
            return $unavailable;
        }
        $record = $response->object();
        if (!$response->ok() || ($record->uuid ?? null) !== $uuid || ($record->status ?? null) === 'error') {
            return $unavailable;
        }

        // A missing balance must not conceal valid NAANs or vice versa.
        $address = $record->wallet_address ?? null;
        $validWallet = self::validWalletAddress($address);
        return [
            'naans' => self::naanList($record->naans ?? null),
            'wallet_address' => $validWallet ? $address : null,
            'balance' => $validWallet && self::validBalance($record->balance_eth ?? null)
                ? (float) $record->balance_eth : null,
        ];
    }

    public function authorizedNaans(string $uuid): ?array
    {
        return $this->overview($uuid)['naans'];
    }

    /** An unavailable registry must never be treated as an empty list. */
    private static function naanList($numbers): ?array
    {
        if (!is_array($numbers)) {
            return null;
        }
        foreach ($numbers as $number) {
            if (!is_string($number) || $number === '') {
                return null;
            }
        }
        return $numbers;
    }

    public function authorizeNaan(string $uuid, string $number): Response
    {
        return $this->request(60)->post(
            $this->authorityUrl($uuid, 'authorize-naan'),
            ['naan' => $number]
        );
    }

    public function clientKey(string $uuid): ?array
    {
        $response = $this->request(5)
            ->get($this->authorityUrl($uuid, 'client-key'));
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
            $this->authorityUrl($uuid, 'client-key'),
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
        $response = $this->request(30)
            ->get($this->authorityUrl($uuid, 'ownership'));
        $count = $response->json('on_chain_count');

        // A missing or contradictory count must never enable deactivation.
        if (!$response->ok() || $response->json('authority_id') !== $uuid
            || $response->json('source') !== 'blockchain' || !is_int($count) || $count < 0
            || $response->json('can_deactivate') !== ($count === 0)) {
            return null;
        }
        return $response->json();
    }

    public function pids(string $uuid, int $page): ?array
    {
        $response = $this->request(180)->get(
            $this->authorityUrl($uuid, 'pids'), ['page' => $page]
        );
        $data = $response->json();
        $count = $data['on_chain_count'] ?? null;
        $size = $data['page_size'] ?? null;
        if (!$response->ok() || ($data['authority_id'] ?? null) !== $uuid || ($data['source'] ?? null) !== 'blockchain'
            || ($data['page'] ?? null) !== $page || !is_int($size) || $size < 1 || $size > 50
            || !is_int($count) || $count < 0 || !is_array($response->object()->records ?? null)
            || count($data['records']) !== min($size, max(0, $count - ($page - 1) * $size))) {
            return null;
        }

        $seen = [];
        foreach ($data['records'] as $record) {
            $ark = $record['ark'] ?? null;
            if (!is_string($ark) || !preg_match('/\Aark:[^\/\s]+\/\S+\z/u', $ark)
                || isset($seen[$ark]) || !is_bool($record['transferable'] ?? null)) {
                return null;
            }
            $seen[$ark] = true;
        }
        return $data;
    }

    public function deactivate(string $uuid): ?Response
    {
        return $this->submit(fn ($http) => $http->post($this->authorityUrl($uuid, 'deactivate')));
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

    /** Admin checks the current owner before writing, including on an explicit retry. */
    public function transferOwner(array $payload): array
    {
        $response = $this->submit(fn ($http) => $http->post($this->url('arks/transfer-owner'), $payload));
        $messages = [
            'ADMIN_WALLET_BUSY' => 'The Admin wallet is busy. Wait until it is available.',
            'DESTINATION_INACTIVE_OR_UNAUTHORIZED' => 'Check destination activation and NAAN authorization.',
            'CHAIN_OWNER_CHANGED' => 'The source no longer owns this PID. Review its current owner.',
            'CHAIN_OWNER_CHANGED_AFTER_TRANSFER' => 'Ownership changed after submission. Check the chain.',
        ];
        $unknown = [
            'status' => 'unconfirmed',
            'message' => $messages[self::conflict($response)] ?? 'Check ownership and any pending transaction before resuming.',
        ];
        if (!$response || !$response->ok() || $response->json('status') !== 'complete'
            || $response->json('ark') !== $payload['ark']) {
            return $unknown;
        }

        // An existing owner has no new receipt. Admin omits both UUIDs in this case.
        $data = $response->json();
        $already = $data['already_at_destination'] ?? null;
        foreach (['source_authority_id', 'target_authority_id'] as $field) {
            if ($already === true && !array_key_exists($field, $data)) {
                continue;
            }
            if (($data[$field] ?? null) !== $payload[$field]) {
                return $unknown;
            }
        }
        if ($already === true && array_key_exists('transaction_hash', $data) && $data['transaction_hash'] === null) {
            return ['status' => 'already_at_destination'];
        }
        $hash = self::transactionHash($data['transaction_hash'] ?? null);
        if ($already === false && $hash !== null) {
            return ['status' => 'transferred', 'transaction_hash' => $hash];
        }
        return $unknown;
    }
}
