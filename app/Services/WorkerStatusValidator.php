<?php

namespace App\Services;

/** Validate Minter's aggregate status before caching or projecting it for a Viewer. */
final class WorkerStatusValidator
{
    private const WORKERS = ['metadata', 'replication', 'chain'];
    private const COUNTERS = ['ready_now', 'waiting', 'failed'];

    public static function valid($data, string $detail): bool
    {
        if (isset($data->error)) {
            return false;
        }
        if ($detail === 'errors') {
            return self::errorPage($data);
        }

        $full = $detail === 'full';
        $workers = $data->workers ?? null;
        if (!is_object($workers) || !array_intersect(self::WORKERS, array_keys((array) $workers))
            || !in_array($data->overall ?? null, ['ok', 'degraded', 'down'], true)) {
            return false;
        }
        if ($full && array_diff(self::WORKERS, array_keys((array) $workers))) {
            return false;
        }

        $states = [];
        $stalled = false;
        foreach ($workers as $name => $worker) {
            if (!self::process($worker, $full)) {
                return false;
            }
            $state = $worker->process_state;
            if ($state !== 'DISABLED') {
                $states[] = $state;
            }
            $stalled = $stalled || ($worker->stalled_suspected ?? false);
            if (($full || $detail === 'workload') && !self::workload($data->workload->$name ?? null)) {
                return false;
            }
        }

        // A partial view may omit the process responsible for a degraded overall state.
        $allDown = $states && !array_diff($states, ['DOWN']);
        $degraded = $stalled || array_intersect($states, ['DOWN', 'PAUSED']);
        $expected = $allDown ? 'down' : ($degraded ? 'degraded' : 'ok');
        if (($full || $data->overall === 'ok') && $data->overall !== $expected) {
            return false;
        }
        if ($full || $detail === 'workload') {
            $errors = $data->errors ?? null;
            if (!self::isCount($errors->total ?? null)
                || !self::breakdown($errors->by_stage ?? null, $errors->total)
                || !self::breakdown($errors->by_code ?? null, $errors->total)
                || !self::counts($data->backlog_age ?? null, ['count'])
                || !self::policy($data->configuration->replication ?? null)) {
                return false;
            }
        }
        if ($full || $detail === 'infrastructure') {
            $infra = $data->infrastructure ?? null;
            return is_bool($infra->rpc->available ?? null) && is_bool($infra->storage->available ?? null)
                && self::isCount($infra->rpc->block_number ?? 0)
                && self::isCount($infra->storage->available_peers ?? 0)
                && self::isCount($infra->storage->min_peers ?? 0);
        }
        return true;
    }

    private static function errorPage($data): bool
    {
        // The summary covers all failures, while pagination reflects the active filters.
        $page = $data->pagination ?? null;
        return is_array($data->items ?? null)
            && self::isCount($data->summary->total ?? null)
            && is_int($page->page ?? null) && $page->page > 0
            && self::isCount($page->total ?? null)
            && self::isCount($page->total_pages ?? null)
            && ($page->total === 0) === ($page->total_pages === 0)
            && ($page->page > $page->total_pages) === empty($data->items);
    }

    private static function process($worker, bool $full): bool
    {
        $state = $worker->process_state ?? null;
        if (!in_array($state, ['STARTING', 'RUNNING', 'SLEEPING', 'PAUSED', 'DOWN', 'DISABLED'], true)) {
            return false;
        }
        $alive = !in_array($state, ['DOWN', 'DISABLED'], true);
        $enabled = $state !== 'DISABLED';
        if ($full && !isset($worker->enabled)) {
            return false;
        }
        return ($worker->alive ?? null) === $alive
            && ($worker->enabled ?? $enabled) === $enabled
            && is_bool($worker->stalled_suspected ?? false)
            && self::counts($worker, ['no_progress_cycles'])
            && self::counts($worker->totals ?? null, ['processed', 'advanced', 'failed'])
            && self::counts($worker->last_cycle ?? null, [
                'observed', 'advanced', 'waiting', 'failed', 'repaired', 'transient_deferred',
            ])
            && self::counts($worker->replication_metrics ?? null, [
                'confirmed_cids', 'pending_cids', 'promotions_accepted', 'batch_latency_ms',
            ]);
    }

    private static function isCount($value): bool
    {
        return is_int($value) && $value >= 0;
    }

    private static function counts($record, array $fields): bool
    {
        if ($record === null) {
            return true;
        }
        if (!is_object($record)) {
            return false;
        }
        foreach ($fields as $field) {
            if (property_exists($record, $field) && !self::isCount($record->$field)) {
                return false;
            }
        }
        return true;
    }

    private static function breakdown($groups, int $total): bool
    {
        if ($groups === null) {
            return true;
        }
        if (!is_object($groups)) {
            return false;
        }
        foreach ($groups as $value) {
            if (!self::isCount($value)) {
                return false;
            }
            $total -= $value;
        }
        return $total === 0;
    }

    private static function workload($work): bool
    {
        // Stage counts come from the same SQL grouping. Global errors are read separately.
        $stages = $work->by_stage ?? null;
        if ($stages !== null && !is_object($stages)) {
            return false;
        }
        foreach (self::COUNTERS as $field) {
            if (!self::isCount($work->$field ?? null)) {
                return false;
            }
            if ($stages !== null) {
                $sum = 0;
                foreach ($stages as $stage) {
                    if (!self::isCount($stage->$field ?? null)) {
                        return false;
                    }
                    $sum += $stage->$field;
                }
                if ($sum !== $work->$field) {
                    return false;
                }
            }
        }
        return self::counts($work, ['ready', 'maintenance_ready', 'arks_awaiting_durability'])
            && ($work->ready ?? $work->ready_now) === $work->ready_now
            && (!isset($work->maintenance_ready, $work->arks_awaiting_durability)
                || $work->maintenance_ready === $work->arks_awaiting_durability)
            && self::breakdown($work->waiting_reasons ?? null, $work->waiting);
    }

    private static function policy($policy): bool
    {
        if ($policy === null) {
            return true;
        }
        $publish = $policy->publish_after_replicas ?? null;
        $target = $policy->target_replicas ?? null;
        return is_int($publish) && $publish >= 1 && is_int($target) && $target >= $publish
            && (!property_exists($policy, 'pin_everywhere') || is_bool($policy->pin_everywhere));
    }
}
