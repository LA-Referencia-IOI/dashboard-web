<?php

namespace Tests\Feature;

use App\Models\User;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LivenessTest extends TestCase
{
    private const CHECK = '/dashboard/tests/api-health/check';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'services.dark' => [],
        ]);
        $this->artisan('migrate')->assertExitCode(0);
        $this->actingAs($this->account(0));
    }

    private function account(int $profile): User
    {
        return User::create([
            'name' => 'Test', 'email' => "role$profile@example.test", 'password' => bcrypt('test'), 'profile' => $profile,
        ]);
    }

    private function healthy(): array
    {
        $chain = ['blockchain_connected' => true, 'current_block' => 0];
        $app = $chain + ['status' => 'healthy', 'metadata_storage' => 'healthy'];
        return [
            'rpc' => ['jsonrpc' => '2.0', 'id' => 1, 'result' => '0x0'],
            'liveness' => ['status' => 'UP'],
            'admin_api' => $chain + ['chain_id' => 123],
            'minter_api' => $app + ['database' => 'healthy', 'rpc' => ['available' => true]],
            'resolver_api' => $app,
            'store_api' => ['status' => 'healthy', 'backend_healthy' => true, 'error' => null, 'cached' => true],
            'ipfs_api' => ['ID' => 'test-kubo'],
            'cluster_api' => ['id' => 'test-cluster', 'error' => '', 'ipfs' => ['id' => 'test-kubo', 'error' => '']],
        ];
    }

    public function test_all_eight_valid_responses_include_block_zero_and_cached_store_health(): void
    {
        $responses = [];
        foreach ($this->healthy() as $name => $body) {
            config(["services.dark.{$name}_url" => "http://$name.test"]);
            $responses["http://$name.test*"] = Http::response($body);
        }
        Http::fake($responses);
        $result = $this->postJson(self::CHECK)->assertOk()->assertJsonCount(8)->json();
        foreach ($result as $row) {
            $this->assertSame('online', $row['status'], $row['env']);
            $this->assertSame(200, $row['code']);
            $this->assertGreaterThanOrEqual(0, $row['time_ms']);
        }
        $this->assertSame('Block 0', $result[0]['message']);
        $this->assertStringContainsString('cached', $result[5]['message']);
        Http::assertSentCount(8);
        $hosts = Http::recorded()->map(fn ($pair) => parse_url($pair[0]->url(), PHP_URL_HOST))->all();
        $this->assertSame([
            'rpc.test', 'liveness.test', 'admin_api.test', 'minter_api.test',
            'resolver_api.test', 'store_api.test', 'ipfs_api.test', 'cluster_api.test',
        ], $hosts);
        $this->assertSame(array_column($result, 'url'), Http::recorded()->map(fn ($pair) => $pair[0]->url())->all());
    }

    public function blockResponses(): array
    {
        $valid = ['jsonrpc' => '2.0', 'id' => 1, 'result' => '0x400'];
        return [
            'genesis' => [['result' => '0x0'] + $valid, 200, '0', 'Block 0'],
            'formatted height' => [$valid, 200, '1,024', 'Block 1,024'],
            'exact large height' => [['result' => '0x20000000000001'] + $valid, 200,
                '9,007,199,254,740,993', 'Block 9,007,199,254,740,993'],
            'different id' => [['id' => 2] + $valid, 200],
            'string id' => [['id' => '1'] + $valid, 200],
            'absent envelope' => [['result' => '0x400'], 200],
            'different version' => [['jsonrpc' => '1.0'] + $valid, 200],
            'error with height' => [['error' => ['code' => -32603]] + $valid, 200],
            'bad height' => [['result' => '0xNotHex'] + $valid, 200],
            'integer overflow' => [['result' => '0xffffffffffffffff'] + $valid, 200],
            'unexpected content' => ['<html>not JSON</html>', 200],
            'partial response' => [$valid, 206],
            'redirect' => [$valid, 302],
            'unavailable' => [$valid, 503],
        ];
    }

    /** @dataProvider blockResponses */
    public function test_both_pages_agree_on_the_block_height(
        $body, int $code, string $display = 'Unavailable', ?string $diagnostic = null
    ): void {
        config(['services.dark.rpc_url' => 'http://rpc.test/']);
        Http::fake(['*' => Http::response($body, $code)]);
        $this->get('/dashboard')->assertOk()->assertViewHas('blockNumber', $display);
        $check = $this->postJson(self::CHECK)->assertOk()
            ->assertJsonPath('0.status', $diagnostic === null ? 'error' : 'online');
        if ($diagnostic !== null) {
            $check->assertJsonPath('0.message', $diagnostic);
        }
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('http://rpc.test', $request->url());
            $this->assertSame(['jsonrpc' => '2.0', 'method' => 'eth_blockNumber', 'params' => [], 'id' => 1], $request->data());
        }
    }

    public function diagnostics(): array
    {
        return [
            'rpc error' => ['rpc', ['error' => ['code' => -32603, 'message' => 'private']], 200, 'error', '-32603'],
            'wrong rpc id' => ['rpc', ['id' => 2], 200, 'error', 'Invalid'],
            'bad height' => ['rpc', ['result' => '123'], 200, 'error', 'Invalid'],
            'Besu down' => ['liveness', ['status' => 'DOWN'], 503, 'error', 'DOWN'],
            'wrong liveness' => ['liveness', ['status' => 'healthy'], 200, 'error', 'Invalid'],
            'admin disconnected' => ['admin_api', ['blockchain_connected' => false], 200, 'error', 'disconnected'],
            'admin bad height' => ['admin_api', ['current_block' => -1], 200, 'error', 'Invalid'],
            'minter degraded' => ['minter_api', ['status' => 'degraded', 'metadata_storage' => 'unhealthy',
                'metadata_storage_error' => 'private'], 200, 'warning', 'metadata storage'],
            'minter database hidden by degradation' => ['minter_api', ['status' => 'degraded',
                'database' => 'unhealthy', 'metadata_storage' => 'unhealthy'], 200, 'error', 'database'],
            'minter unavailable' => ['minter_api', ['status' => 'unhealthy', 'database' => 'unhealthy',
                'database_error' => 'private'], 503, 'error', 'database'],
            'minter contradicts rpc' => ['minter_api', ['rpc' => ['available' => false]], 200, 'error', 'RPC'],
            'resolver offline dependencies' => ['resolver_api', ['status' => 'degraded', 'blockchain_connected' => false,
                'metadata_storage' => 'unhealthy', 'current_block' => null], 200, 'warning', 'RPC, metadata storage'],
            'resolver missing storage' => ['resolver_api', ['metadata_storage' => null], 200, 'error', 'Invalid'],
            'store missing peers' => ['store_api', ['available_cluster_peers' => 0, 'min_cluster_peers' => 1,
                'error' => 'private'], 503, 'error', 'visible 0, required 1 (cached)'],
            'store invalid counts' => ['store_api', ['available_cluster_peers' => '2', 'min_cluster_peers' => 1],
                200, 'error', 'Invalid'],
            'store unavailable' => ['store_api', ['status' => 'unhealthy', 'backend_healthy' => false,
                'error' => 'private'], 503, 'error', 'backend'],
            'store contradictory flag' => ['store_api', ['backend_healthy' => false], 200, 'error', 'backend'],
            'store duplicate identities' => ['store_api', ['duplicate_ipfs_peer_ids' => ['private' => ['a', 'b']]], 200, 'error', 'Duplicate'],
            'Kubo missing ID' => ['ipfs_api', ['ID' => '  '], 200, 'error', 'identity'],
            'Cluster error' => ['cluster_api', ['error' => 'private'], 200, 'error', 'Cluster'],
            'Cluster has no Kubo' => ['cluster_api', ['ipfs' => ['error' => 'private']], 200, 'error', 'Kubo'],
            'unexpected 2xx' => ['ipfs_api', [], 202, 'error', '202'],
            'redirect' => ['admin_api', [], 302, 'error', '302'],
        ];
    }

    /** @dataProvider diagnostics */
    public function test_interprets_service_contracts(string $name, array $change, int $code, string $status, string $message): void
    {
        config(["services.dark.{$name}_url" => 'http://service.test']);
        Http::fake(['*' => Http::response($change + $this->healthy()[$name], $code)]);
        $rows = $this->postJson(self::CHECK)->assertOk()->assertDontSee('private')->json();
        $row = collect($rows)->firstWhere('code', $code);
        $this->assertSame($status, $row['status']);
        $this->assertStringContainsString($message, $row['message']);
        Http::assertSentCount(1);
    }

    public function test_malformed_bodies_never_look_healthy(): void
    {
        foreach ($this->healthy() as $name => $body) {
            config(["services.dark.{$name}_url" => 'http://service.test']);
        }
        $responses = Http::sequence();
        foreach (['<html>private</html>', [], 'null', 'true', '12', ['private'], '{}', ''] as $body) {
            $responses->push($body);
        }
        Http::fake(['*' => $responses]);
        $rows = $this->postJson(self::CHECK)->assertOk()->assertDontSee('private')->json();
        $this->assertSame(array_fill(0, 8, 'error'), array_column($rows, 'status'));
    }

    public function test_timeout_does_not_expose_transport_details(): void
    {
        config(['services.dark.admin_api_url' => 'http://admin.test']);
        Http::fake(function () {
            $cause = new ConnectException('private', new Request('GET', 'http://admin.test'), null, ['errno' => 28]);
            throw new ConnectionException('private', 0, $cause);
        });
        $this->postJson(self::CHECK)->assertOk()->assertDontSee('private')
            ->assertJsonPath('2.status', 'offline')
            ->assertJsonPath('2.message', defined('CURLE_OPERATION_TIMEDOUT') ? 'Request timed out' : 'Connection failed');
    }

    public function test_viewer_sees_degradation_without_service_details(): void
    {
        config(['services.dark.resolver_api_url' => 'http://resolver.test']);
        Http::fake(['*' => Http::response([
            'status' => 'degraded', 'blockchain_connected' => false, 'metadata_storage' => 'healthy',
        ])]);
        $this->actingAs($this->account(2))->postJson(self::CHECK)->assertOk()
            ->assertJsonPath('4.status', 'warning')->assertJsonPath('4.message', 'Service degraded')
            ->assertDontSee('resolver.test')->assertDontSee('RPC');
    }

    public function test_transport_failure_is_isolated_and_diagnostics_are_role_scoped(): void
    {
        config([
            'services.dark.rpc_url' => 'http://rpc.test',
            'services.dark.liveness_url' => 'http://rpc.test/liveness',
            'services.dark.admin_api_url' => 'http://admin.test',
        ]);
        Http::fake([
            'http://rpc.test' => function () { throw new ConnectionException('private'); },
            'http://rpc.test/liveness' => Http::response(['status' => 'UP']),
            '*' => Http::response(['blockchain_connected' => false, 'reason' => 'private']),
        ]);
        $operator = $this->actingAs($this->account(3))->postJson(self::CHECK)->assertOk()->assertDontSee('private');
        $operator->assertJsonPath('0.status', 'offline')->assertJsonPath('1.status', 'online')
            ->assertJsonPath('2.status', 'error')->assertSee('disconnected');
        $this->actingAs($this->account(2))->postJson(self::CHECK)->assertOk()
            ->assertJsonPath('0.message', 'Health check failed')->assertJsonPath('2.message', 'Health check failed')
            ->assertDontSee('private')->assertDontSee('rpc.test')->assertDontSee('admin.test');
    }
}
