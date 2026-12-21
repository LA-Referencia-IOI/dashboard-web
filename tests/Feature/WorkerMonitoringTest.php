<?php

namespace Tests\Feature;

use App\Models\User;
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
        $this->actingAs(User::create([
            'profile' => 3, 'name' => 'Operator', 'email' => 'operator@example.org', 'password' => bcrypt('test'),
        ]));
    }

    private function status(int $total = 0): array
    {
        return [
            'overall' => 'degraded',
            'workers' => ['chain' => ['alive' => false, 'process_state' => 'DOWN']],
            'workload' => ['chain' => ['failed' => $total, 'ready_now' => 1, 'waiting' => 2]],
            'errors' => ['total' => $total],
            'infrastructure' => ['rpc' => ['available' => false], 'storage' => ['available' => true]],
        ];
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
}
