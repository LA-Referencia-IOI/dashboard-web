<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\WorkerStatusCache;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WorkerMonitoringTest extends TestCase
{
    private const API = '/dashboard/workers/api-data';
    private const FULL = self::API . '?detail=full';
    private const ERRORS = '/dashboard/workers/errors/api-data';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'services.dark.worker_status_url' => 'http://minter.test/api/v1/worker/status/',
            'cache.default' => 'array',
        ]);
        $this->artisan('migrate')->assertExitCode(0);
        $this->signInAs(3);
    }

    private function status(int $total = 0): array
    {
        return [
            'overall' => 'degraded',
            'workers' => [
                'metadata' => ['enabled' => true, 'alive' => true, 'process_state' => 'RUNNING'],
                'replication' => ['enabled' => false, 'alive' => false, 'process_state' => 'DISABLED'],
                'chain' => ['enabled' => true, 'alive' => false, 'process_state' => 'DOWN'],
            ],
            'workload' => [
                'metadata' => ['failed' => 0, 'ready_now' => 0, 'waiting' => 0],
                'replication' => ['failed' => 0, 'ready_now' => 0, 'waiting' => 0],
                'chain' => ['failed' => $total, 'ready_now' => 1, 'waiting' => 2],
            ],
            'errors' => ['total' => $total],
            'infrastructure' => ['rpc' => ['available' => false], 'storage' => ['available' => true]],
        ];
    }

    private function signInAs(int $profile): void
    {
        $this->actingAs(User::create([
            'profile' => $profile, 'name' => 'Member', 'email' => uniqid('member') . '@example.org',
            'password' => bcrypt('test'),
        ]));
    }

    private function diagnostics(): array
    {
        $data = $this->status(3);
        $data['workers']['chain']['last_error'] = 'internal chain diagnostic';
        $data['workers']['replication'] = [
            'enabled' => true, 'alive' => true, 'process_state' => 'SLEEPING', 'last_error' => 'internal exception',
            'last_cycle_at' => '2026-03-05T12:15:00',
            'totals' => ['processed' => 17, 'trace' => 'internal exception'],
            'last_cycle' => ['observed' => 6, 'advanced' => 2, 'trace' => 'internal details'],
            'replication_metrics' => ['confirmed_cids' => 7, 'pending_cids' => 1, 'batch_latency_ms' => 0],
        ];
        $data['workload']['replication'] = [
            'failed' => 0, 'ready_now' => 3, 'waiting' => 3, 'arks_awaiting_durability' => 5,
            'waiting_reasons' => ['replica_target' => 2, 'internal reason' => 1],
            'by_stage' => ['replication' => ['ready_now' => 3, 'waiting' => 3, 'failed' => 0, 'trace' => 'internal trace']],
        ];
        $data['configuration']['replication'] = [
            'pin_everywhere' => true, 'publish_after_replicas' => 2, 'target_replicas' => 4,
            'internal_url' => 'http://internal.test',
        ];
        $data['infrastructure']['rpc']['last_error'] = 'internal rpc details';
        $data['infrastructure']['storage']['last_error'] = 'internal storage details';
        $data['infrastructure']['storage']['available_peers'] = 2;
        $data['errors']['items'] = [['ark' => 'internal PID']];
        $data['backlog_age'] = ['count' => 4, 'p95_seconds' => 1.5, 'trace' => 'internal exception'];
        $data['new_field'] = 'internal';
        return $data;
    }

    public function test_home_reads_only_the_current_minter_snapshot_without_loading_or_extending_it(): void
    {
        config(['services.dark.rpc_url' => null]);
        Http::fake(['*' => Http::response($this->diagnostics())]);
        $this->get('/dashboard')->assertOk()->assertSeeText('Not checked')
            ->assertSeeText('Check workers')->assertSee(route('workers.index'));
        Http::assertNothingSent();

        $this->getJson(self::FULL)->assertOk();
        $this->travel(29)->seconds();
        $this->get('/dashboard')->assertOk()->assertViewHas('permanentFailures', 3)
            ->assertSee('<p class="h3">3</p>', false)->assertSee(route('workers.errors'))
            ->assertDontSee('internal chain diagnostic');
        $this->signInAs(2);
        $this->get('/dashboard')->assertOk()->assertSeeText('Workers snapshot')
            ->assertViewHas('permanentFailures', 3)->assertDontSee(route('workers.errors'))
            ->assertDontSee('internal PID')->assertDontSee('internal chain diagnostic');

        $url = config('services.dark.worker_status_url');
        config(['services.dark.worker_status_url' => 'http://other.test/status']);
        $this->get('/dashboard')->assertOk()->assertSeeText('Not checked');
        config(['services.dark.worker_status_url' => $url]);
        $this->travel(2)->seconds();
        $this->get('/dashboard')->assertOk()->assertSeeText('Not checked');
        Http::assertSentCount(1);
    }

    public function test_home_distinguishes_a_cached_zero_from_a_failed_refresh(): void
    {
        config(['services.dark.rpc_url' => null]);
        Http::fakeSequence()->push($this->status())->pushStatus(503);
        $this->getJson(self::FULL)->assertOk();
        $this->get('/dashboard')->assertOk()->assertViewHas('permanentFailures', 0)
            ->assertSeeText('Workers snapshot')->assertDontSeeText('Not checked');
        $this->getJson(self::FULL . '&refresh=1')->assertStatus(503);
        $this->get('/dashboard')->assertOk()->assertSeeText('Not checked')->assertDontSeeText('Workers snapshot');
        Http::assertSentCount(2);
    }

    public function test_home_stays_available_if_the_worker_cache_is_not_configured_correctly(): void
    {
        config(['services.dark.rpc_url' => null, 'cache.default' => 'missing-store']);
        Http::fake();
        $this->get('/dashboard')->assertOk()->assertSeeText('Not checked')->assertDontSee('missing-store');
        Http::assertNothingSent();
    }

    public function test_viewer_projection_applies_after_cache_reads_and_refreshes_in_both_directions(): void
    {
        $body = $this->diagnostics();
        Http::fake(['*' => Http::response($body)]);
        $this->getJson(self::FULL)->assertOk()->assertExactJson($body);
        foreach ([2, 1] as $profile) {
            $this->signInAs($profile);
            $this->getJson(self::FULL)->assertOk()->assertDontSee('internal')
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonPath('workers.replication.last_cycle.observed', 6)
                ->assertJsonPath('workers.replication.totals.processed', 17)
                ->assertJsonPath('backlog_age.p95_seconds', 1.5)
                ->assertJsonPath('workers.replication.replication_metrics.batch_latency_ms', 0)
                ->assertJsonPath('workload.replication.arks_awaiting_durability', 5)
                ->assertJsonPath('workload.replication.by_stage.replication.ready_now', 3)
                ->assertJsonPath('workload.replication.waiting_reasons.replica_target', 2)
                ->assertJsonPath('configuration.replication.pin_everywhere', true)
                ->assertJsonPath('configuration.replication.publish_after_replicas', 2)
                ->assertJsonPath('configuration.replication.target_replicas', 4)
                ->assertJsonPath('infrastructure.storage.available_peers', 2)
                ->assertJsonPath('infrastructure.rpc.available', false)
                ->assertJsonPath('errors.total', 3);
            $this->getJson(self::ERRORS)->assertForbidden();
        }
        Http::assertSentCount(1);
        $this->getJson(self::FULL . '&refresh=1')->assertOk()->assertDontSee('internal');
        $this->signInAs(0);
        $this->getJson(self::FULL)->assertOk()->assertExactJson($body);
        Http::assertSentCount(2);
    }

    public function test_viewer_never_receives_unfiltered_status_even_on_a_cold_cache_or_partial_read(): void
    {
        $data = $this->diagnostics();
        $data['configuration']['replication']['pin_everywhere'] = false;
        $data['workers']['replication']['last_cycle']['duration_seconds'] = ['error' => 'internal failure'];
        $data['workers']['replication']['pause_reason'] = 'internal timeout';
        $data['workers']['replication']['last_cycle_at'] = 'internal path';
        Http::fake(['*' => Http::response($data)]);
        $this->signInAs(2);
        foreach (['simple', 'infrastructure', 'workload', 'full'] as $detail) {
            $this->getJson(self::API . '?detail=' . $detail)->assertOk()
                ->assertDontSee('internal')->assertDontSee('last_error')
                ->assertJsonPath('configuration.replication.pin_everywhere', false)
                ->assertJsonPath('workers.chain.alive', false);
        }
        $this->signInAs(3);
        $this->getJson(self::FULL)->assertOk()->assertExactJson($data);
        Http::assertSentCount(4);
    }

    public function test_viewer_receives_the_same_unavailable_status_when_minter_fails(): void
    {
        $this->signInAs(2);
        Http::fakeSequence()->push(['detail' => 'internal'], 503)->push(['overall' => 'ok']);
        $this->getJson(self::FULL)->assertStatus(503)->assertDontSee('internal');
        $this->getJson(self::FULL)->assertStatus(502);
    }

    public function test_only_full_status_is_cached_and_success_expires_after_thirty_seconds(): void
    {
        Http::fakeSequence()->push($this->status())->push($this->status(1))->push($this->status(2));
        $this->getJson(self::FULL)->assertOk()->assertJsonPath('errors.total', 0);
        $this->getJson(self::FULL)->assertOk()->assertJsonPath('errors.total', 0);
        $this->getJson(self::FULL . '&refresh=1')->assertOk()->assertJsonPath('errors.total', 1);
        $this->travel(29)->seconds();
        $this->getJson(self::FULL)->assertOk()->assertJsonPath('errors.total', 1);
        $this->travel(2)->seconds();
        $this->getJson(self::FULL)->assertOk()->assertJsonPath('errors.total', 2);
        Http::assertSentCount(3);
    }

    public function test_simple_and_partial_views_do_not_share_the_full_cache(): void
    {
        Http::fake(['*' => Http::response($this->status())]);
        $this->getJson(self::API . '?detail=invalid')->assertStatus(422);
        foreach (['simple', 'workload', 'infrastructure'] as $detail) {
            $this->getJson(self::API . '?detail=' . $detail)->assertOk();
            $this->getJson(self::API . '?detail=' . $detail)->assertOk();
        }
        Http::assertSentCount(6);
    }

    public function test_failed_refresh_does_not_cache_an_error_or_keep_an_old_success(): void
    {
        $incomplete = $this->status();
        unset($incomplete['errors']);
        Http::fakeSequence()->push($this->status(1))->push(['detail' => 'internal details'], 503)
            ->push('invalid JSON')->push($incomplete)->push($this->status(2));
        $this->getJson(self::FULL)->assertOk();
        $this->getJson(self::FULL . '&refresh=1')->assertStatus(503)->assertDontSee('internal details');
        $this->getJson(self::FULL)->assertStatus(502);
        $this->getJson(self::FULL)->assertStatus(502);
        $this->getJson(self::FULL)->assertOk()->assertJsonPath('errors.total', 2);
        Http::assertSentCount(5);
    }

    public function test_transport_failure_releases_the_lock_and_hides_internal_urls(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            if (++$calls === 1) {
                throw new ConnectionException('timeout contacting http://minter.test');
            }
            return Http::response($this->status());
        });
        $this->getJson(self::FULL)->assertStatus(503)->assertDontSee('minter.test');
        $this->getJson(self::FULL)->assertOk();
    }

    public function test_errors_keep_filtered_totals_separate_and_forward_only_supported_filters(): void
    {
        $data = [
            'summary' => ['total' => 18],
            'pagination' => ['page' => 1, 'total' => 0, 'total_pages' => 0, 'page_size' => 50],
            'items' => [],
        ];
        Http::fakeSequence()->push(['error' => 'internal details'], 503)->push(['items' => []])->push($data);
        $this->getJson(self::ERRORS)->assertStatus(503)->assertDontSee('internal details');
        $this->getJson(self::ERRORS)->assertStatus(502);
        $filters = ['stage' => 'chain', 'authority_id' => 'example', 'error_code' => 'chain_reverted', 'page' => '1', 'page_size' => '50'];
        $this->getJson(self::ERRORS . '?' . http_build_query($filters + ['ignored' => 'ignore']))->assertExactJson($data);
        Http::assertSent(function ($request) use ($filters) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            return $request->method() === 'GET' && parse_url($request->url(), PHP_URL_PATH) === '/api/v1/worker/errors'
                && $query === $filters;
        });
    }

    public function test_missing_configuration_and_invalid_heartbeat_never_look_healthy(): void
    {
        Http::fake(['*' => Http::response(['overall' => 'ok'])]);
        $this->getJson(self::API)->assertStatus(502);
        config(['services.dark.worker_status_url' => '']);
        $this->getJson(self::FULL)->assertStatus(500);
        $this->getJson(self::ERRORS)->assertStatus(500);
        Http::assertSentCount(1);
    }

    public function test_reduced_status_is_allowed_only_for_partial_views(): void
    {
        $partial = $this->status();
        unset($partial['workers']['chain'], $partial['workload']['chain']);
        Http::fake(['*' => Http::response($partial)]);
        foreach (['simple', 'infrastructure', 'workload'] as $detail) {
            $this->getJson(self::API . '?detail=' . $detail)->assertOk();
        }
        $this->getJson(self::FULL)->assertStatus(502);
        Http::assertSentCount(4);
    }

    public function test_disabled_workers_do_not_mask_an_outage_or_count_as_down(): void
    {
        $data = $this->status();
        $data['workers']['metadata'] = $data['workers']['replication'];
        $data['overall'] = 'down';
        $sequence = Http::fakeSequence()->push($data);
        $data['workers']['chain'] = $data['workers']['replication'];
        $data['overall'] = 'ok';
        $sequence->push($data);
        $this->getJson(self::FULL)->assertOk()->assertJsonPath('overall', 'down');
        $this->getJson(self::FULL . '&refresh=1')->assertOk()->assertJsonPath('overall', 'ok');
    }

    public function test_inconsistent_snapshots_never_reach_the_cache_or_home(): void
    {
        $sequence = Http::fakeSequence()->push($this->status(1));
        $invalid = [
            'workers.chain.alive' => true,
            'workers.metadata.enabled' => false,
            'workers.metadata.process_state' => 'unknown',
            'overall' => 'ok',
            'workload.chain' => null,
            'workload.chain.failed' => -1,
            'workload.chain.ready_now' => '1',
            'workload.metadata.waiting' => null,
            'workload.replication.by_stage.replication.ready_now' => 4,
            'workload.replication.waiting_reasons.replica_target' => -1,
            'workload.replication.maintenance_ready' => 6,
            'workers.replication.replication_metrics.pending_cids' => -1,
            'configuration.replication.target_replicas' => 1,
            'configuration.replication.pin_everywhere' => 'true',
            'errors.by_stage' => ['chain' => 2],
            'errors.by_code' => ['unknown' => -1, 'other' => 4],
            'infrastructure.storage.available_peers' => -1,
            'infrastructure.rpc.available' => 1,
            'backlog_age.count' => -1,
        ];
        foreach ($invalid as $path => $value) {
            $body = $this->diagnostics();
            data_set($body, $path, $value);
            $sequence->push($body);
        }
        $sequence->push($this->status(2));
        $this->getJson(self::FULL)->assertOk();
        $refresh = '&refresh=1';
        foreach ($invalid as $path => $value) {
            $response = $this->getJson(self::FULL . $refresh);
            $this->assertSame(502, $response->status(), $path);
            $response->assertDontSee('internal');
            $this->assertNull(WorkerStatusCache::permanentFailures());
            $refresh = '';
        }
        $this->getJson(self::FULL)->assertOk()->assertJsonPath('errors.total', 2);
        $this->getJson(self::FULL)->assertOk();
        Http::assertSentCount(count($invalid) + 2);
    }

    public function test_independent_sql_reads_and_missing_optional_policy_are_valid(): void
    {
        $data = $this->diagnostics();
        unset($data['configuration']['replication']['pin_everywhere']);
        $data['errors'] = ['total' => 4, 'by_stage' => ['chain' => 4], 'by_code' => ['unknown' => 4]];
        $data['infrastructure']['storage'] = ['available' => false, 'available_peers' => null];
        Http::fake(['*' => Http::response($data)]);
        $this->getJson(self::FULL)->assertOk()->assertJsonPath('errors.total', 4);
    }
}
