<?php

namespace Tests\Feature;

use App\Models\Authority;
use App\Models\User;
use App\Services\AdminAuthorityApi;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AuthorityLifecycleTest extends TestCase
{
    private $authority;
    private $registryUrl;
    private $newKey;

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
            'client_public_key' => base64_encode(str_repeat('a', 32)),
        ])->fresh();
        $this->registryUrl = 'http://admin.test/api/v1/admin/authority/' . $this->authority->id;
        $this->newKey = base64_encode(str_repeat('b', 32));
    }

    private function record(bool $active = true): array
    {
        return [
            'uuid' => $this->authority->id, 'wallet_address' => '0x' . str_repeat('a', 40),
            'active' => $active, 'balance_eth' => 0.125, 'naans' => [],
        ];
    }

    private function activate(): void
    {
        $this->authority->update(['status' => 'active', 'wallet_address' => $this->record()['wallet_address']]);
    }

    private function deactivate()
    {
        return $this->post(route('authorities.deactivate', $this->authority), ['confirmation' => 'deactivate']);
    }

    private function changeKey()
    {
        return $this->put(route('authorities.clientKey', $this->authority), ['client_public_key' => $this->newKey]);
    }

    public function test_admin_requests_preserve_deadlines_and_never_follow_redirects(): void
    {
        $sent = [];
        Http::fake(function ($request, $options) use (&$sent) {
            $this->assertFalse($options['allow_redirects']);
            $this->assertTrue($request->hasHeader('Accept', 'application/json'));
            $sent[] = [$request->method(), $request->url(), $options['timeout']];
            return Http::response([], 302, ['Location' => 'http://other.test/']);
        });

        $api = new AdminAuthorityApi();
        $api->authority('unit/1');
        $api->ownership('unit/1');
        $api->authorizeNaan('unit/1', '12345');
        $api->fund('unit/1', 1.0);
        $api->deactivate('unit/1');

        $url = 'http://admin.test/api/v1/admin/authority/unit%2F1';
        $this->assertSame([
            ['GET', $url, 5],
            ['GET', "$url/ownership", 30],
            ['POST', "$url/authorize-naan", 60],
            ['POST', "$url/fund", 120],
            ['POST', "$url/deactivate", 180],
        ], $sent);
    }

    public function test_registration_conflict_reads_the_existing_uuid_including_inactive_state(): void
    {
        Http::fakeSequence()->push(['error' => 'AUTHORITY_ALREADY_EXISTS'], 409)->push($this->record(false));
        $this->post(route('authorities.register', $this->authority))->assertSessionHas('code', 'success');
        $saved = $this->authority->fresh();
        $this->assertSame('disabled', $saved->status);
        $this->assertSame($this->record()['wallet_address'], $saved->wallet_address);
        $this->assertSame(0.125, (float) $saved->balance);
        Http::assertSentInOrder([
            fn ($r) => $r->method() === 'POST' && $r['uuid'] === $saved->id,
            fn ($r) => $r->method() === 'GET' && $r->url() === $this->registryUrl,
        ]);
    }

    public function test_unverified_registration_does_not_change_pending_fields(): void
    {
        $before = $this->authority->getAttributes();
        $sequence = Http::fakeSequence();
        foreach (['uuid' => 'another', 'active' => 'false', 'wallet_address' => 'not a wallet'] as $field => $bad) {
            $invalid = [$field => $bad] + $this->record();
            $sequence->push($invalid)->push($invalid);
            $this->post(route('authorities.register', $this->authority))->assertSessionHas('code', 'warning');
            $this->assertSame($before, $this->authority->fresh()->getAttributes());
        }
        Http::assertSentCount(6);
    }

    public function test_wallet_contention_is_distinct_from_duplicate_registration_and_owned_pids(): void
    {
        Http::fake(fn () => Http::response(['detail' => 'ADMIN_WALLET_BUSY'], 409));
        $this->post(route('authorities.register', $this->authority))
            ->assertSessionHas('message', fn ($message) => str_contains($message, 'wallet is busy'));
        $this->assertSame('pending', $this->authority->fresh()->status);
        $this->activate();
        $this->deactivate()->assertSessionHas('message', fn ($message) => str_contains($message, 'wallet is busy'));
        $this->changeKey()->assertSessionHas('message', fn ($message) => str_contains($message, 'wallet is busy'));
        $this->assertSame('active', $this->authority->fresh()->status);
        $this->assertSame($this->authority->client_public_key, $this->authority->fresh()->client_public_key);
        Http::assertSentCount(3);
    }

    public function test_only_an_ownership_conflict_tells_the_operator_to_transfer_pids(): void
    {
        $this->activate();
        Http::fakeSequence()->push([], 409, ['X-DARK-Error-Code' => 'AUTHORITY_HAS_ASSOCIATED_PIDS'])
            ->push(['message' => 'upstream details'], 403);
        $this->deactivate()->assertSessionHas('message', fn ($message) => str_contains($message, 'Transfer the PIDs'));
        $this->deactivate()->assertSessionHas('message', fn ($message) => str_contains($message, 'could not be confirmed')
            && !str_contains($message, 'upstream details'));
        $this->assertSame('active', $this->authority->fresh()->status);
        Http::assertSentCount(2);
    }

    public function test_deactivation_with_a_confirmed_receipt_needs_no_registry_read(): void
    {
        $this->activate();
        Http::fakeSequence()->push(['status' => 'success', 'transaction_hash' => '0x' . str_repeat('a', 64)]);
        $this->deactivate()->assertSessionHas('code', 'success');
        $this->assertSame('disabled', $this->authority->fresh()->status);
        Http::assertSentCount(1);
    }

    public function test_hashless_deactivation_requires_the_same_inactive_authority(): void
    {
        $this->activate();
        $receipt = ['status' => 'success', 'transaction_hash' => null];
        Http::fakeSequence()->push($receipt)->push(['uuid' => 'another'] + $this->record(false))
            ->push([], 204)->push($this->record())->push($receipt)->push($this->record(false));
        foreach ([1, 2] as $attempt) {
            $this->deactivate()->assertSessionHas('code', 'warning');
            $this->assertSame('active', $this->authority->fresh()->status);
        }
        $this->deactivate()->assertSessionHas('code', 'success');
        $this->assertSame('disabled', $this->authority->fresh()->status);
        Http::assertSentCount(6);
    }

    public function test_bad_key_receipts_cannot_overwrite_the_local_key_without_exact_confirmation(): void
    {
        $this->activate();
        $sequence = Http::fakeSequence();
        $key = ['uuid' => $this->authority->id, 'active' => true, 'client_public_key' => $this->newKey];
        foreach ([
            ['uuid' => 'another'], ['active' => false], ['client_public_key' => $this->authority->client_public_key],
            ['key_id' => 'inconsistent'], ['client_public_key' => []],
        ] as $invalid) {
            $sequence->push(['status' => 'success', 'transaction_hash' => 'confirmed'])->push($invalid + $key);
            $this->changeKey()->assertSessionHas('code', 'danger');
            $this->assertSame($this->authority->client_public_key, $this->authority->fresh()->client_public_key);
        }
        Http::assertSentCount(10);
    }

    public function test_lost_replies_are_reconciled_with_one_read_and_no_second_write(): void
    {
        $requests = [];
        Http::fake(function ($request) use (&$requests) {
            $requests[] = [$request->method(), $request->url()];
            if ($request->method() !== 'GET') {
                throw new ConnectionException('simulated lost response');
            }
            if ($request->url() === $this->registryUrl . '/client-key') {
                return Http::response([
                    'uuid' => $this->authority->id, 'active' => true, 'client_public_key' => $this->newKey,
                    'key_id' => hash('sha256', base64_decode($this->newKey)),
                ]);
            }
            return Http::response($this->record(count($requests) === 2));
        });
        $this->post(route('authorities.register', $this->authority))->assertSessionHas('code', 'success');
        $this->assertSame('active', $this->authority->fresh()->status);
        $this->changeKey()->assertSessionHas('code', 'success');
        $this->assertSame($this->newKey, $this->authority->fresh()->client_public_key);
        $this->deactivate()->assertSessionHas('code', 'success');
        $this->assertSame('disabled', $this->authority->fresh()->status);
        $this->assertSame([
            ['POST', 'http://admin.test/api/v1/admin/authority'], ['GET', $this->registryUrl],
            ['PUT', $this->registryUrl . '/client-key'], ['GET', $this->registryUrl . '/client-key'],
            ['POST', $this->registryUrl . '/deactivate'], ['GET', $this->registryUrl],
        ], $requests);
    }

    public function test_redirect_and_unavailable_read_leave_the_authority_active(): void
    {
        $this->activate();
        Http::fakeSequence()->push([], 307, ['Location' => 'http://other.test/'])->push([], 503);
        $this->deactivate()->assertSessionHas('code', 'warning');
        $this->assertSame('active', $this->authority->fresh()->status);
        Http::assertSentInOrder([
            fn ($r) => $r->method() === 'POST',
            fn ($r) => $r->method() === 'GET' && $r->url() === $this->registryUrl,
        ]);
    }

    public function test_local_failure_after_confirmation_does_not_resend(): void
    {
        $this->activate();
        DB::statement("CREATE TRIGGER reject_update BEFORE UPDATE ON authorities BEGIN SELECT RAISE(ABORT, 'cut'); END");
        Http::fakeSequence()->push(['status' => 'success', 'transaction_hash' => str_repeat('f', 64)]);
        $this->deactivate()->assertSessionHas('code', 'danger')
            ->assertSessionHas('message', fn ($message) => str_contains($message, 'could not save it locally'));
        $this->assertSame('active', $this->authority->fresh()->status);
        Http::assertSentCount(1);
    }

    public function test_deactivation_form_requires_a_consistent_empty_inventory_for_this_uuid(): void
    {
        $this->activate();
        $empty = [
            'authority_id' => $this->authority->id, 'source' => 'blockchain',
            'can_deactivate' => true, 'on_chain_count' => 0,
        ];
        $sequence = Http::fakeSequence();
        foreach ([['authority_id' => 'other'], ['on_chain_count' => 1], ['on_chain_count' => '0'], ['source' => 'local']] as $invalid) {
            $sequence->push([], 503)->push($invalid + $empty);
            $this->get(route('authorities.show', $this->authority))->assertOk()
                ->assertSeeText('Ownership inventory is unavailable.')
                ->assertDontSeeText('Confirm deactivation');
        }
        $sequence->push([], 503)->push($empty);
        $this->get(route('authorities.show', $this->authority))->assertOk()->assertSeeText('Confirm deactivation');
    }

    public function test_failed_read_after_an_ambiguous_write_keeps_the_old_key(): void
    {
        $this->activate();
        $requests = [];
        Http::fake(function ($request) use (&$requests) {
            $requests[] = $request->method();
            if ($request->method() === 'GET') {
                throw new ConnectionException('private upstream details');
            }
            return Http::response(['status' => 'error', 'transaction_hash' => str_repeat('b', 64)]);
        });
        $this->changeKey()->assertSessionHas('code', 'danger')
            ->assertSessionHas('message', fn ($message) => !str_contains($message, 'private upstream details'));
        $this->assertSame(['PUT', 'GET'], $requests);
        $this->assertSame($this->authority->client_public_key, $this->authority->fresh()->client_public_key);
    }
}
