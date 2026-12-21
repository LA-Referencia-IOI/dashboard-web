<?php

namespace App\Services;

use App\Models\Authority;
use App\Models\Naan;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;

class NaanAuthorization
{
    private $api;

    public function __construct(AdminAuthorityApi $api)
    {
        $this->api = $api;
    }

    /** Each NAAN is independent. A later failure cannot undo an on-chain transaction. */
    public function assign(Authority $authority, iterable $naans): array
    {
        $authorized = $this->api->authorizedNaans($authority->id);
        if ($authorized === null) {
            return [
                'success' => false, 'status' => 503,
                'message' => 'Cannot check permissions with Admin API. No authorizations were submitted.',
            ];
        }

        $confirmed = [];
        $pending = [];
        $failureStatus = 503;
        foreach ($naans as $naan) {
            if (!in_array($naan->naan, $authorized, true)) {
                $status = $this->requestPermission($authority->id, $naan->naan);
                if ($status !== 200) {
                    $failureStatus = $status;
                    $pending[] = $naan->naan;
                    continue;
                }
            }

            if ($this->linkConfirmed($authority, $naan)) {
                $confirmed[] = $naan->naan;
            } else {
                $failureStatus = 409;
                $pending[] = $naan->naan;
            }
        }

        $message = $confirmed ? 'Authorized and linked: ' . implode(', ', $confirmed) . '.' : '';
        if ($pending) {
            $message .= ' Could not confirm or link: ' . implode(', ', $pending) . '. Check permissions before retrying.';
        }
        return ['success' => !$pending, 'status' => $pending ? $failureStatus : 200, 'message' => trim($message)];
    }

    private function requestPermission(string $uuid, string $number): int
    {
        try {
            $response = $this->api->authorizeNaan($uuid, $number);
            if ($response->ok() && $response->json('status') === 'success') {
                return 200;
            }
            if ($response->clientError()) {
                return $response->status();
            }
        } catch (ConnectionException $error) {
            // The transaction may have succeeded even though the response was lost.
        }

        // Reconcile by reading the registry. Never repeat a POST in the same request.
        return in_array($number, $this->api->authorizedNaans($uuid) ?? [], true) ? 200 : 503;
    }

    private function linkConfirmed(Authority $authority, Naan $naan): bool
    {
        // A concurrent edit can change the number during the network call. Lock
        // only for the local write, using the same row as the registry editor.
        return DB::transaction(function () use ($authority, $naan) {
            $current = Naan::lockForUpdate()->find($naan->id);
            if (!$current || $current->naan !== $naan->naan) {
                return false;
            }
            $authority->naans()->syncWithoutDetaching([$current->id]);
            return true;
        });
    }
}
