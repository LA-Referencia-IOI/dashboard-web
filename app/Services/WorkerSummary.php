<?php

namespace App\Services;

/** Only the fields used for aggregate monitoring may cross the Viewer boundary. */
final class WorkerSummary
{
    private const STATES = ['STARTING', 'RUNNING', 'SLEEPING', 'DOWN', 'PAUSED', 'DISABLED'];
    private const WAIT_REASONS = [
        'cluster_pinning', 'initial_visibility', 'replica_target', 'storage_backoff',
        'rpc_backoff', 'chain_confirmation', 'cluster_queued', 'none', 'unknown',
    ];

    public static function forViewer(object $data): array
    {
        $summary = ['overall' => $data->overall, 'workers' => []];
        foreach ($data->workers as $name => $worker) {
            if (!in_array($name, ['metadata', 'replication', 'chain'], true)) {
                continue;
            }
            $summary['workers'][$name] = self::process($worker);
            if (is_object($data->workload->$name ?? null)) {
                $summary['workload'][$name] = self::workload($data->workload->$name);
            }
        }

        if (isset($data->errors->total)) {
            $summary['errors'] = self::metrics($data->errors, ['total']);
        }
        if (isset($data->backlog_age)) {
            $summary['backlog_age'] = self::metrics($data->backlog_age, [
                'count', 'oldest_seconds', 'p50_seconds', 'p95_seconds',
            ]);
        }
        if (isset($data->configuration->replication)) {
            $summary['configuration']['replication'] = self::metrics($data->configuration->replication, [
                'pin_everywhere', 'publish_after_replicas', 'target_replicas',
            ]);
        }
        if (isset($data->infrastructure)) {
            $summary['infrastructure'] = [
                'rpc' => self::metrics($data->infrastructure->rpc ?? null, ['available', 'block_number']),
                'storage' => self::metrics($data->infrastructure->storage ?? null, [
                    'available', 'available_peers', 'min_peers', 'duplicate_ipfs_peer_ids',
                ]),
            ];
        }
        return $summary;
    }

    private static function process(object $worker): array
    {
        $result = self::metrics($worker, [
            'alive', 'enabled', 'heartbeat_age_seconds', 'wake_in_seconds',
            'no_progress_cycles', 'stalled_suspected',
        ]);
        $result['process_state'] = in_array($worker->process_state, self::STATES, true)
            ? $worker->process_state : 'UNKNOWN';
        if (in_array($worker->pause_reason ?? null, [
            'rpc_unavailable', 'storage_unavailable', 'chain_stalled', 'chain_congested',
        ], true)) {
            $result['pause_reason'] = $worker->pause_reason;
        }
        $result['last_cycle_at'] = self::timestamp($worker->last_cycle_at ?? null);
        $result['last_cycle'] = self::metrics($worker->last_cycle ?? null, [
            'observed', 'advanced', 'waiting', 'repaired', 'failed', 'transient_deferred', 'duration_seconds',
        ]);
        if (isset($worker->totals)) {
            $result['totals'] = self::metrics($worker->totals, ['processed', 'advanced', 'failed']);
        }
        if (isset($worker->replication_metrics)) {
            $result['replication_metrics'] = self::metrics($worker->replication_metrics, [
                'confirmed_cids', 'pending_cids', 'promotions_accepted', 'batch_latency_ms',
            ]);
        }
        return $result;
    }

    private static function workload(object $work): array
    {
        $result = self::metrics($work, [
            'failed', 'ready', 'ready_now', 'waiting', 'oldest_wait_seconds', 'arks_awaiting_durability', 'maintenance_ready',
        ]);
        if (in_array($work->availability_pressure ?? null, ['normal', 'busy', 'saturated'], true)) {
            $result['availability_pressure'] = $work->availability_pressure;
        }
        $result['next_action_at'] = self::timestamp($work->next_action_at ?? null);
        $result['waiting_reasons'] = (object) self::metrics($work->waiting_reasons ?? null, self::WAIT_REASONS);
        if (is_object($work->by_stage ?? null)) {
            $stages = [];
            foreach (['metadata', 'availability', 'replication', 'chain'] as $stage) {
                if (isset($work->by_stage->$stage)) {
                    $stages[$stage] = self::metrics($work->by_stage->$stage, ['ready_now', 'waiting', 'failed']);
                }
            }
            $result['by_stage'] = (object) $stages;
        }
        return $result;
    }

    // Selecting field names alone would allow nested error objects or text in a counter.
    private static function metrics($source, array $keys): array
    {
        $fields = array_intersect_key((array) $source, array_flip($keys));
        return array_filter($fields, static function ($value) {
            return is_int($value) || is_float($value) || is_bool($value);
        });
    }

    private static function timestamp($value): ?string
    {
        return is_string($value) && preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)?\z/', $value)
            ? $value : null;
    }
}
