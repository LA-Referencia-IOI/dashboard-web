<?php

namespace Tests\Feature;

use App\Models\Authority;
use App\Models\PidTransferBatch;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class PidTransferTest extends TestCase
{
    private $source;
    private $admin;
    private $input;
    private $page;
    private $prepare;
    private $step;
    private $close;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'services.dark.admin_api_url' => 'http://admin.test/',
        ]);
        $this->artisan('migrate')->assertExitCode(0);
        $this->admin = $this->user(0);
        $this->actingAs($this->admin);
        $this->source = Authority::create([
            'name' => 'Source', 'responsible' => 'Owner', 'email' => 'owner@example.test', 'status' => 'active',
        ]);
        $this->input = [
            'external_target_authority_id' => (string) Str::uuid(),
            'reason' => 'Test transfer',
            'arks' => ['ark:12345/a', 'ark:12345/b', 'ark:12345/c'],
        ];
        $this->page = route('authorities.pids', $this->source);
        $this->prepare = route('authorities.transferPids', $this->source);
        $this->step = route('authorities.transferStep', $this->source);
        $this->close = route('authorities.transferClose', $this->source);
    }

    private function user(int $profile): User
    {
        return User::create([
            'name' => 'Test', 'profile' => $profile, 'email' => uniqid() . '@example.org', 'password' => bcrypt('test'),
        ]);
    }

    private function prepare(): PidTransferBatch
    {
        $this->post($this->prepare, $this->input)->assertRedirect($this->page);
        return PidTransferBatch::current($this->admin->id, $this->source->id);
    }

    private function receipt(array $payload): array
    {
        return [
            'status' => 'complete', 'ark' => $payload['ark'], 'transaction_hash' => '0x' . str_repeat('a', 64),
            'already_at_destination' => false, 'source_authority_id' => $this->source->id,
            'target_authority_id' => $this->input['external_target_authority_id'],
        ];
    }

    public function test_interruption_logout_and_lost_reply_resume_the_same_destination_only(): void
    {
        $requests = [];
        $owners = [];
        Http::fake(function ($request) use (&$requests, &$owners) {
            $this->assertSame('POST', $request->method());
            $this->assertSame('http://admin.test/api/v1/admin/arks/transfer-owner', $request->url());
            $this->assertSame($this->input['external_target_authority_id'], $request['target_authority_id']);
            $this->assertSame($this->source->id, $request['source_authority_id']);
            $this->assertSame('Test transfer', $request['reason']);
            $ark = $request['ark'];
            $requests[] = $ark;
            if (isset($owners[$ark])) {
                return Http::response(['status' => 'complete', 'ark' => $ark,
                    'transaction_hash' => null, 'already_at_destination' => true]);
            }
            $owners[$ark] = $request['target_authority_id'];
            if (count($requests) === 2) {
                throw new ConnectionException('Lost reply after commit');
            }
            return Http::response($this->receipt($request->data()));
        });

        $batch = $this->prepare();
        $this->get($this->page)->assertOk()->assertSee('Start transfer')->assertSee('pid-run')->assertSee('await fetch(run.dataset.url');
        $this->assertSame([], $requests);
        $this->postJson($this->step, ['token' => $batch->token])->assertJsonPath('status', 'transferred');
        // Lose the browser's copy of the receipt and sign in again.
        Auth::logout();
        session()->invalidate();
        $this->get($this->page)->assertRedirect();
        $this->actingAs($this->admin->fresh());
        $this->get($this->page)->assertOk()->assertSee('Resume transfer')->assertSee('0x' . str_repeat('a', 64));
        $this->postJson($this->step, ['token' => $batch->token])->assertStatus(409);
        $this->assertSame(['ark:12345/a'], $requests);

        $this->postJson($this->step, ['token' => $batch->refresh()->token])->assertJsonPath('status', 'unconfirmed');
        $this->get($this->page)->assertSee('Unconfirmed')->assertSee('Pending')->assertDontSee('Lost reply');
        $this->assertCount(1, $batch->refresh()->receipts);
        $this->assertCount(2, $requests);
        $this->postJson($this->step, ['token' => $batch->token, 'target_authority_id' => (string) Str::uuid(),
            'reason' => 'changed', 'arks' => ['ark:12345/x']])->assertJsonPath('status', 'already_at_destination');
        $this->postJson($this->step, ['token' => $batch->refresh()->token])->assertJsonPath('status', 'transferred');
        $this->get($this->page)->assertSee('All selected PIDs confirmed')->assertSee('Already at destination')
            ->assertDontSee('Resume transfer');
        $this->postJson($this->step, ['token' => $batch->refresh()->token])->assertStatus(409);
        $this->assertSame(['ark:12345/a', 'ark:12345/b', 'ark:12345/b', 'ark:12345/c'], $requests);
        $this->assertSame($this->input['arks'], array_keys($owners));
        $this->post($this->close, ['token' => $batch->token, 'confirm' => '1'])->assertRedirect($this->page);
        $this->assertNull($batch->refresh()->open);
        $this->assertCount(3, $batch->receipts);
    }

    public function test_crash_before_receipt_keeps_claim_and_fences_late_writer(): void
    {
        $batch = $this->prepare();
        $attempts = 0;
        Http::fake(function ($request) use ($batch, &$attempts) {
            if (++$attempts === 1) {
                $busy = $batch->fresh();
                $this->assertTrue($busy->busy());
                $this->get($this->page)->assertSee('Awaiting confirmation')->assertDontSee('Start transfer');
                $this->postJson($this->step, ['token' => $busy->token])->assertStatus(409);
                $this->postJson($this->close, ['token' => $busy->token, 'confirm' => true])->assertStatus(409);
                // Simulate process loss and a late first response after another request reconciles.
                $this->travel(211)->seconds();
                $this->get($this->page)->assertSee('Resume transfer')->assertSee('No result recorded');
                $this->postJson($this->step, ['token' => $busy->token])->assertJsonPath('status', 'already_at_destination');
                return Http::response($this->receipt($request->data()));
            }
            return Http::response(['status' => 'complete', 'ark' => $request['ark'],
                'already_at_destination' => true, 'transaction_hash' => null]);
        });
        $this->postJson($this->step, ['token' => $batch->token])->assertStatus(409);
        $this->assertSame([['status' => 'already_at_destination']], $batch->fresh()->receipts);
        $this->assertSame(2, $attempts);
    }

    public function test_closed_batch_and_other_accounts_cannot_resume_or_replace_a_selection(): void
    {
        Http::fake();
        $batch = $this->prepare();
        $fields = ['token' => $batch->token, 'confirm' => true];
        foreach ([2, 3, 0] as $profile) {
            $this->actingAs($this->user($profile));
            $this->postJson($this->step, $fields)->assertStatus($profile === 0 ? 409 : 403);
            $this->postJson($this->close, $fields)->assertStatus($profile === 0 ? 409 : 403);
        }
        $this->actingAs($this->admin);
        $this->post($this->prepare, ['reason' => 'replace'] + $this->input)->assertSessionHasErrors('arks');
        $this->assertSame('Test transfer', $batch->fresh()->reason);
        $this->postJson($this->close, ['token' => $batch->token])->assertStatus(422);
        $this->post($this->close, $fields)->assertRedirect($this->page);
        $this->assertNotSame($batch->id, $this->prepare()->id);
        $this->postJson($this->step, $fields)->assertStatus(409);
        $this->postJson($this->close, $fields)->assertStatus(409);
        Http::assertNothingSent();
    }

    public function test_pending_batch_blocks_deletion_until_explicit_close(): void
    {
        Http::fake(['*' => Http::response([], 503)]);
        $batch = $this->prepare();
        $other = $this->user(0);
        $url = route('users.destroy', $this->admin);
        $this->actingAs($other)->from(route('users.index'))->delete($url)
            ->assertRedirect(route('users.index'))->assertSessionHasErrors('pid_batch');
        $this->get(route('users.index'))->assertSeeText('pending PID');
        $this->actingAs($this->admin)->postJson($this->step, ['token' => $batch->token])
            ->assertJsonPath('status', 'unconfirmed');
        $this->actingAs($other)->deleteJson($url)->assertStatus(422)->assertJsonValidationErrors('pid_batch');
        $this->assertNotNull($this->admin->fresh());
        $this->actingAs($this->admin)->post($this->close, ['token' => $batch->refresh()->token, 'confirm' => true])
            ->assertRedirect($this->page);
        $this->actingAs($other)->delete($url)->assertRedirect(route('users.index'));
        $this->assertNull($this->admin->fresh());
        $this->assertNull($batch->fresh()->open);
        Http::assertSentCount(1);
    }

    public function test_partial_batch_blocks_demotion_but_allows_contact_changes_and_completion(): void
    {
        Http::fake(fn ($request) => Http::response($this->receipt($request->data())));
        $this->input['arks'] = ['ark:12345/a', 'ark:12345/b'];
        $batch = $this->prepare();
        $this->postJson($this->step, ['token' => $batch->token])->assertOk();
        $other = $this->user(0);
        $url = route('users.update', $this->admin);
        $data = ['email' => $this->admin->email, 'name' => 'Updated'];
        $this->actingAs($other);
        foreach ([2, 3] as $profile) {
            $this->putJson($url, $data + ['profile' => $profile])->assertStatus(422)->assertJsonValidationErrors('pid_batch');
        }
        $this->assertSame(0, $this->admin->fresh()->profile);
        $this->assertSame($this->admin->name, $this->admin->fresh()->name);
        $this->put($url, $data + ['profile' => 0])->assertRedirect(route('users.index'));
        $this->assertSame('Updated', $this->admin->fresh()->name);
        $this->actingAs($this->admin->fresh())->postJson($this->step, ['token' => $batch->refresh()->token])->assertOk();
        $this->actingAs($other)->put($url, $data + ['profile' => 3])->assertRedirect(route('users.index'));
        $this->assertSame(3, $this->admin->fresh()->profile);
        $this->assertCount(2, $batch->fresh()->receipts);
    }

    public function test_complete_batch_does_not_block_deletion_and_keeps_its_receipt(): void
    {
        Http::fake(fn ($request) => Http::response($this->receipt($request->data())));
        $this->input['arks'] = ['ark:12345/a'];
        $batch = $this->prepare();
        $this->postJson($this->step, ['token' => $batch->token])->assertJsonPath('status', 'transferred');
        $this->actingAs($this->user(0))->delete(route('users.destroy', $this->admin))->assertRedirect(route('users.index'));
        $this->assertNull($this->admin->fresh());
        $this->assertSame('transferred', $batch->fresh()->receipts[0]['status']);
    }

    public function test_bad_selections_are_rejected_before_preparation(): void
    {
        Http::fake();
        foreach ([
            ['arks' => []], ['arks' => [['wrong']]], ['arks' => ['ark:123/a', 'ark:/123/a']],
            ['arks' => array_map(fn ($n) => 'ark:123/' . $n, range(1, 51))],
            ['external_target_authority_id' => strtoupper($this->source->id)],
            ['target_authority_id' => (string) Str::uuid()], ['reason' => '   '],
        ] as $invalid) {
            $this->postJson($this->prepare, $invalid + $this->input)->assertStatus(422);
        }
        $this->assertSame(0, PidTransferBatch::count());
        Http::assertNothingSent();
    }

    public function test_partial_receipts_conflicts_and_unrelated_responses_never_advance(): void
    {
        $batch = $this->prepare();
        $receipt = $this->receipt(['ark' => $batch->arks[0]]);
        $sequence = Http::sequence();
        foreach ([
            ['ark' => 'ark:12345/another'], ['transaction_hash' => 'short'], ['transaction_hash' => null],
            ['source_authority_id' => $batch->target_authority_id], ['target_authority_id' => 'wrong'],
            ['status' => 'pending'], ['already_at_destination' => true], ['already_at_destination' => 'false'],
        ] as $invalid) {
            $sequence->push($invalid + $receipt);
        }
        $sequence->push($receipt, 202)->push($receipt, 302, ['Location' => 'http://unexpected.test'])
            ->push('private', 503)->push(['detail' => 'ADMIN_WALLET_BUSY'], 409);
        Http::fake(['*' => $sequence]);
        for ($i = 0; $i < 12; ++$i) {
            $this->postJson($this->step, ['token' => $batch->refresh()->token])
                ->assertJsonPath('status', 'unconfirmed')->assertDontSee('private');
            $this->assertSame([], $batch->fresh()->receipts);
        }
        $this->get($this->page)->assertSee('wallet is busy');
        Http::assertSentCount(12);
    }

    public function test_full_page_with_a_listed_destination_preserves_order_across_page_reload(): void
    {
        $target = Authority::create([
            'name' => 'Destination', 'responsible' => 'Test', 'email' => 'dest@example.test', 'status' => 'active',
        ]);
        $arks = array_map(fn ($n) => 'ark:12345/item/' . $n, range(1, 50));
        $calls = [];
        Http::fake(function ($request) use (&$calls, $target) {
            $calls[] = $request['ark'];
            $this->assertSame($target->id, $request['target_authority_id']);
            return Http::response(['target_authority_id' => $target->id] + $this->receipt($request->data()));
        });
        $this->post($this->prepare, [
            'target_authority_id' => $target->id, 'reason' => 'Full page', 'arks' => $arks,
        ])->assertRedirect($this->page);
        $token = PidTransferBatch::current($this->admin->id, $this->source->id)->token;
        foreach ($arks as $i => $ark) {
            if ($i === 25) {
                $this->get($this->page)->assertOk()->assertSee('Resume transfer');
            }
            $token = $this->postJson($this->step, ['token' => $token])
                ->assertOk()->assertJsonPath('ark', $ark)->json('token');
        }
        $this->assertSame($arks, $calls);
        $this->get($this->page)->assertSee('All selected PIDs confirmed');
    }

    public function test_inventory_must_match_the_authority_and_page(): void
    {
        $page = ['source' => 'blockchain', 'authority_id' => $this->source->id, 'page' => 1,
            'page_size' => 50, 'records' => [['ark' => 'ark:12345/test', 'transferable' => true]], 'on_chain_count' => 1];
        Http::fake(['*' => Http::sequence()->push($page)->push(['page' => 2] + $page)
            ->push(['authority_id' => 'wrong'] + $page)->push(['records' => []] + $page)
            ->push(['records' => [['ark' => 'ark:12345/test', 'transferable' => 'false']]] + $page)]);
        $this->get($this->page)->assertOk()->assertSee('ark:12345/test')->assertSee('Review transfer');
        for ($i = 0; $i < 4; ++$i) {
            $this->get($this->page)->assertOk()->assertSee('inventory is unavailable')->assertDontSee('Review transfer');
        }
    }
}
