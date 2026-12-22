<?php

namespace Tests\Feature;

use App\Models\Authority;
use App\Models\WalletTransfer;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

class WalletOperationsTest extends TestCase
{
    private const MASTER = '/dashboard/master-wallet';
    private $authority;
    private $url;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'services.dark.admin_api_url' => 'http://admin.test/',
        ]);
        $this->artisan('migrate')->assertExitCode(0);
        $this->actingAs(User::create([
            'profile' => 0, 'name' => 'Admin', 'email' => 'admin@example.org', 'password' => bcrypt('test'),
        ]));
        $this->authority = Authority::create([
            'name' => 'Example', 'responsible' => 'Contact', 'email' => 'a@example.org',
            'status' => 'active', 'wallet_address' => 'example-wallet', 'balance' => 12,
        ]);
        $this->url = '/dashboard/authority/' . $this->authority->id;
    }

    public function test_confirmed_funding_logs_the_receipt_for_browser_and_json_requests(): void
    {
        $first = '0x' . str_repeat('a', 64);
        $second = str_repeat('b', 64);
        Http::fakeSequence()->push(['status' => 'success', 'transaction_hash' => $first])
            ->push(['status' => 'success', 'transaction_hash' => $second]);

        $this->postJson($this->url . '/fund', ['request_id' => (string) Str::uuid(), 'amount' => '0.05'])->assertOk()
            ->assertJson(['success' => true, 'tx_hash' => $first]);
        $this->post($this->url . '/fund', ['request_id' => (string) Str::uuid(), 'amount' => '0.1'])->assertRedirect($this->url)
            ->assertSessionHas('code', 'success');
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request->url() === 'http://admin.test/api/v1/admin/authority/' . $this->authority->id . '/fund'
            && $request->data() === ['amount_eth' => 0.05]);
        $this->assertDatabaseCount('wallet_transfers', 2);
        $this->assertDatabaseHas('wallet_transfers', [
            'authority_id' => $this->authority->id, 'amount' => 0.05, 'tx_hash' => $first,
        ]);
        $this->assertDatabaseHas('wallet_transfers', ['amount' => 0.1, 'tx_hash' => $second]);
    }

    public function test_repeating_one_order_returns_the_receipt_without_sending_again(): void
    {
        $hash = '0x' . str_repeat('b', 64);
        Http::fake(['*' => Http::response(['status' => 'success', 'transaction_hash' => $hash])]);
        $order = ['request_id' => (string) Str::uuid(), 'amount' => '0.05'];
        $this->postJson($this->url . '/fund', $order)->assertOk()->assertJson(['tx_hash' => $hash]);
        $this->postJson($this->url . '/fund', $order)->assertOk()->assertJson(['tx_hash' => $hash]);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('wallet_transfers', 1);
    }

    public function test_a_request_id_cannot_be_reused_for_another_amount_recipient_or_administrator(): void
    {
        $hash = str_repeat('a', 64);
        Http::fake(['*' => Http::response(['status' => 'success', 'transaction_hash' => $hash])]);
        $order = ['request_id' => (string) Str::uuid(), 'amount' => '0.05'];
        $this->postJson($this->url . '/fund', $order)->assertOk();
        $this->postJson($this->url . '/fund', ['amount' => '0.1'] + $order)
            ->assertStatus(409)->assertDontSee($hash);
        $other = Authority::create([
            'name' => 'Other', 'responsible' => 'Contact', 'email' => 'other@example.test', 'status' => 'active',
        ]);
        $this->postJson(route('authorities.fund', $other), $order)->assertStatus(409)->assertDontSee($hash);
        $this->actingAs(User::create([
            'profile' => 0, 'name' => 'Another', 'email' => 'another@example.test', 'password' => bcrypt('test'),
        ]));
        $this->postJson($this->url . '/fund', $order)->assertStatus(409)->assertDontSee($hash);
        Http::assertSentCount(1);
    }

    public function test_browser_form_replay_is_safe_and_new_order_allows_the_same_amount(): void
    {
        $sent = 0;
        Http::fake(function ($request) use (&$sent) {
            if ($request->method() === 'GET') {
                return Http::response([], 503);
            }
            $sent++;
            return Http::response(['status' => 'success', 'transaction_hash' => hash('sha256', (string) $sent)]);
        });
        $getId = function () {
            $page = $this->get($this->url)->assertOk()->getContent();
            $this->assertStringContainsString('step="0.0001"', $page);
            $this->assertStringContainsString('min="0.0001"', $page);
            $this->assertStringContainsString('max="9999999999.9999"', $page);
            $this->assertSame(1, preg_match('/name="request_id" value="([^"]+)"/', $page, $matches));
            $this->assertTrue(Str::isUuid($matches[1]));
            return $matches[1];
        };
        $first = $getId();
        $this->post($this->url . '/fund', ['request_id' => $first, 'amount' => '0.0500'])
            ->assertSessionHas('code', 'success');
        $this->post($this->url . '/fund', ['request_id' => strtoupper($first), 'amount' => '0.05'])
            ->assertSessionHas('message', fn ($text) => str_contains($text, 'No new funds sent'));
        $this->assertSame(1, $sent);
        $second = $getId();
        $this->assertNotSame($first, $second);
        $this->post($this->url . '/fund', ['request_id' => $second, 'amount' => '0.05'])
            ->assertSessionHas('code', 'success');
        $this->assertSame(2, $sent);
        $this->assertDatabaseCount('wallet_transfers', 2);
    }

    public function test_unknown_outcome_blocks_only_the_original_order(): void
    {
        Http::fakeSequence()->push([], 503)->push(['status' => 'success', 'transaction_hash' => str_repeat('c', 64)]);
        $order = ['request_id' => (string) Str::uuid(), 'amount' => '1'];
        $this->postJson($this->url . '/fund', $order)->assertStatus(503);
        $this->postJson($this->url . '/fund', $order)->assertStatus(409);
        $this->postJson($this->url . '/fund', ['request_id' => (string) Str::uuid()] + $order)->assertOk();
        $this->postJson($this->url . '/fund', $order)->assertStatus(409);
        $this->assertDatabaseCount('wallet_transfers', 1);
        Http::assertSentCount(2);
    }

    public function invalidReceipts(): array
    {
        return [
            'explicit error' => [200, ['status' => 'error', 'transaction_hash' => str_repeat('a', 64)], 502],
            'no hash' => [200, ['status' => 'success', 'transaction_hash' => null], 502],
            'bad hash' => [200, ['status' => 'success', 'transaction_hash' => 'abc'], 502],
            'invalid JSON' => [200, 'not JSON', 502],
            'accepted only' => [202, ['status' => 'success', 'transaction_hash' => str_repeat('b', 64)], 502],
            'forbidden' => [403, ['detail' => 'internal error'], 403],
            'unavailable' => [503, ['detail' => 'internal error'], 503],
        ];
    }

    /** @dataProvider invalidReceipts */
    public function test_no_unconfirmed_transfer_is_recorded(int $status, $body, int $expected): void
    {
        Http::fake(['*' => Http::response($body, $status)]);
        $order = ['request_id' => (string) Str::uuid(), 'amount' => 1];
        $this->postJson($this->url . '/fund', $order)->assertStatus($expected)
            ->assertJson(['success' => false])->assertDontSee('internal error');
        $this->postJson($this->url . '/fund', $order)->assertStatus(409);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('wallet_transfers', 0);
    }

    public function test_lost_reply_is_not_replayed_or_recorded(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            throw new ConnectionException('internal timeout');
        });
        $order = ['request_id' => (string) Str::uuid(), 'amount' => 1];
        $this->post($this->url . '/fund', $order)->assertRedirect($this->url)
            ->assertSessionHas('code', 'danger')
            ->assertSessionHas('message', fn ($text) => str_contains($text, 'Verify the transaction on chain'));
        $this->travel(2)->days();
        $this->postJson($this->url . '/fund', $order)->assertStatus(409);
        $this->assertSame(1, $calls);
        $this->assertDatabaseCount('wallet_transfers', 0);
    }

    public function test_local_write_failure_preserves_the_confirmed_hash_and_warns_against_resending(): void
    {
        $hash = str_repeat('a', 64);
        Http::fake(['*' => Http::response(['status' => 'success', 'transaction_hash' => $hash])]);
        DB::statement("CREATE TRIGGER reject_transfer BEFORE INSERT ON wallet_transfers
            BEGIN SELECT RAISE(ABORT, 'simulated failure'); END");
        $order = ['request_id' => (string) Str::uuid(), 'amount' => 1];
        $this->postJson($this->url . '/fund', $order)->assertStatus(500)
            ->assertJson(['success' => false, 'tx_hash' => $hash])->assertSee('Do not resend');
        $this->postJson($this->url . '/fund', $order)->assertStatus(409);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('wallet_transfers', 0);
    }

    public function test_invalid_amounts_do_not_claim_an_order_or_submit_funds(): void
    {
        Http::fake();
        $order = ['request_id' => (string) Str::uuid()];
        foreach ([
            '0.00009', '-1', '0.12345', '0.123456789', 0.12345, 0.10000000000000002,
            '9999999999.99991', '10000000000', 10000000000, '1e100', '1e999', '0,5',
        ] as $amount) {
            $this->postJson($this->url . '/fund', $order + ['amount' => $amount])
                ->assertStatus(422)->assertJsonValidationErrors('amount');
        }
        $this->from($this->url)->post($this->url . '/fund', $order + ['amount' => '0.123456789'])
            ->assertRedirect($this->url)->assertSessionHasErrors('amount');
        $this->assertDatabaseCount('wallet_funding_requests', 0);
        $this->assertDatabaseCount('wallet_transfers', 0);
        Http::assertNothingSent();
    }

    public function test_funding_limits_and_equivalent_numeric_replays_preserve_the_amount(): void
    {
        $hash = '0x' . str_repeat('c', 64);
        Http::fake(['*' => Http::response(['status' => 'success', 'transaction_hash' => $hash])]);
        foreach (['0.0001', '9999999999.9999'] as $amount) {
            $order = ['request_id' => (string) Str::uuid()];
            $this->postJson($this->url . '/fund', $order + ['amount' => $amount])->assertOk();
            $this->postJson($this->url . '/fund', $order + ['amount' => (float) $amount])
                ->assertOk()->assertJson(['tx_hash' => $hash]);
            $this->assertDatabaseHas('wallet_funding_requests', $order + ['amount' => $amount]);
            $this->assertDatabaseHas('wallet_transfers', ['amount' => $amount]);
            Http::assertSent(fn ($request) => json_encode($request['amount_eth']) === $amount);
        }
        Http::assertSentCount(2);
    }

    public function test_correcting_an_invalid_amount_can_use_the_unclaimed_order_id(): void
    {
        Http::fake(['*' => Http::response(['status' => 'success', 'transaction_hash' => str_repeat('e', 64)])]);
        $order = ['request_id' => (string) Str::uuid()];
        $this->postJson($this->url . '/fund', $order + ['amount' => '0.01234'])->assertStatus(422);
        $this->postJson($this->url . '/fund', $order + ['amount' => '0.0123'])->assertOk();
        Http::assertSentCount(1);
        $this->assertDatabaseHas('wallet_transfers', ['amount' => '0.0123']);
    }

    public function test_invalid_amount_or_missing_configuration_never_sends_funds(): void
    {
        Http::fake();
        $order = ['request_id' => (string) Str::uuid(), 'amount' => 1];
        $this->postJson($this->url . '/fund', ['amount' => 0] + $order)->assertJsonValidationErrors('amount');
        $this->postJson($this->url . '/fund', ['amount' => 1])->assertJsonValidationErrors('request_id');
        $this->postJson($this->url . '/fund', ['request_id' => 'invalid'] + $order)->assertJsonValidationErrors('request_id');
        config(['services.dark.admin_api_url' => null]);
        $this->postJson($this->url . '/fund', $order)->assertStatus(500);
        $this->assertDatabaseCount('wallet_funding_requests', 0);
        $this->get(self::MASTER)->assertOk()->assertSeeText('Unavailable');
        Http::assertNothingSent();
    }

    public function test_master_wallet_distinguishes_zero_from_unavailable_without_recording_samples(): void
    {
        DB::table('master_balance_histories')->insert(['balance' => 999]);
        Http::fakeSequence()->push([], 503)
            ->push(['blockchain_connected' => true, 'admin_balance_eth' => 12.5])
            ->push(['blockchain_connected' => false, 'admin_balance_eth' => 0])
            ->push(['status' => 'error', 'blockchain_connected' => true, 'admin_balance_eth' => 0])
            ->push(['blockchain_connected' => true, 'admin_balance_eth' => 'bad'])
            ->push(['blockchain_connected' => true, 'admin_balance_eth' => 0]);

        foreach (['Unavailable', '12.5000 dark', 'Unavailable', 'Unavailable', 'Unavailable', '0.0000 dark'] as $balance) {
            $this->get(self::MASTER)->assertOk()->assertSeeText($balance)
                ->assertSeeText('No transfers recorded.')->assertDontSee('masterBalanceChart');
        }
        Http::assertSentCount(6);
        $this->assertDatabaseCount('master_balance_histories', 1);
        $this->assertDatabaseHas('master_balance_histories', ['balance' => 999]);
    }

    public function test_master_wallet_paginates_tied_transfers_even_if_the_balance_is_unavailable(): void
    {
        // The gateway strips the prefix before forwarding each page request.
        URL::forceRootUrl('https://dashboard.example.org/admin');
        URL::forceScheme('https');
        $internal = 'http://internal.test' . self::MASTER;
        Http::fake(['*' => Http::response([], 503)]);
        $time = now();
        $rows = [];
        for ($i = 1; $i <= 26; $i++) {
            $rows[] = [
                'authority_id' => $this->authority->id,
                'amount' => 0.125,
                'tx_hash' => hash('sha256', (string) $i),
                'created_at' => $time,
            ];
        }
        WalletTransfer::insert($rows);

        $this->get($internal)->assertOk()->assertSeeText('Unavailable')
            ->assertSeeText('Example')->assertSeeText('0.125')
            ->assertSeeInOrder([$rows[25]['tx_hash'], $rows[1]['tx_hash']])
            ->assertDontSee($rows[0]['tx_hash'])
            ->assertSee('https://dashboard.example.org/admin/dashboard/master-wallet?page=2');
        $this->get($internal . '?page=2')->assertOk()
            ->assertSee($rows[0]['tx_hash'])->assertDontSee($rows[1]['tx_hash']);
        $this->assertDatabaseCount('wallet_transfers', 26);
        Http::assertSentCount(2);
    }

    public function test_unreachable_admin_does_not_display_a_stored_balance_or_assume_no_permissions(): void
    {
        Http::fake(function () {
            throw new ConnectionException('timeout');
        });
        $this->getJson($this->url . '/api-data')->assertOk()->assertExactJson([
            'naans' => null, 'naans_count' => 'Unavailable', 'balance' => 'Unavailable',
            'wallet_address' => $this->authority->wallet_address,
        ]);
        $this->assertEquals(12, $this->authority->fresh()->balance);
    }

    public function test_one_authority_read_validates_permissions_and_balance_independently(): void
    {
        $record = [
            'uuid' => $this->authority->id, 'naans' => ['01234'],
            'wallet_address' => '0x' . str_repeat('b', 40), 'balance_eth' => 0,
        ];
        Http::fakeSequence()
            ->push(['balance_eth' => null] + $record)
            ->push(['wallet_address' => 'invalid'] + $record)
            ->push(['naans' => ['key' => '01234']] + $record)
            ->push(['naans' => []] + $record)
            ->push(['uuid' => 'another'] + $record)
            ->push(['status' => 'error'] + $record)
            ->push($record, 503);

        $url = $this->url . '/api-data';
        for ($i = 0; $i < 2; $i++) {
            $this->getJson($url)->assertOk()->assertJson(['naans' => ['01234'], 'balance' => 'Unavailable']);
        }
        $this->getJson($url)->assertOk()
            ->assertJson(['balance' => '0.0000 dark', 'naans' => null, 'naans_count' => 'Unavailable']);
        $this->getJson($url)->assertOk()->assertJson(['naans' => [], 'naans_count' => 0]);
        for ($i = 0; $i < 3; $i++) {
            $this->getJson($url)->assertOk()->assertExactJson([
                'naans' => null, 'naans_count' => 'Unavailable', 'balance' => 'Unavailable',
                'wallet_address' => $this->authority->wallet_address,
            ]);
        }
        Http::assertSentCount(7);
        $this->assertEquals(12, $this->authority->fresh()->balance);
        $this->assertDatabaseCount('authority_balance_histories', 0);
    }
}
