<?php

namespace Tests\Feature;

use App\Models\Authority;
use App\Models\Naan;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NaanAuthorizationTest extends TestCase
{
    private $authority;
    private $naan;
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
        $this->authority = Authority::create(['name' => 'Example', 'responsible' => 'Contact', 'email' => 'a@example.org']);
        $this->naan = Naan::create(['naan' => '01234', 'organization_name' => 'Example']);
        $this->url = '/dashboard/authority/' . $this->authority->id;
    }

    private function registry(array $numbers): array
    {
        return ['uuid' => $this->authority->id, 'naans' => $numbers];
    }

    public function test_missing_configuration_cannot_produce_a_local_authorization(): void
    {
        config(['services.dark.admin_api_url' => null]);
        Http::fake();
        $this->post($this->url . '/sync-naans', ['naans' => [$this->naan->id]])->assertSessionHas('code', 'warning');
        $this->get($this->url . '/add-naans')->assertOk()->assertSeeText('NAAN permissions are unavailable');
        $this->assertDatabaseCount('authority_naan', 0);
        Http::assertNothingSent();
    }

    public function test_mismatched_or_unavailable_registry_blocks_writes_and_does_not_report_zero(): void
    {
        Http::fakeSequence()->push(['uuid' => 'another', 'naans' => []])
            ->push([], 503)->push(['balance_eth' => 1]);
        $this->postJson($this->url . '/authorize-naan', ['naan' => '01234'])->assertStatus(503);
        $this->getJson($this->url . '/api-data')->assertJson(['naans_count' => 'Unavailable', 'naans' => null]);
        $this->assertDatabaseCount('authority_naan', 0);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    public function test_partial_batch_keeps_only_confirmed_links_and_allows_retry(): void
    {
        $other = Naan::create(['naan' => '12345', 'organization_name' => 'Other']);
        Http::fake(function ($request) {
            if ($request->method() === 'GET') {
                return Http::response($this->registry($this->authority->naans()->pluck('naan')->all()));
            }
            $this->assertSame('http://admin.test/api/v1/admin/authority/' . $this->authority->id . '/authorize-naan', $request->url());
            $this->assertFalse($this->authority->naans()->where('naan', $request['naan'])->exists());
            return $request['naan'] === '01234' ? Http::response(['status' => 'success'])
                : Http::response(['error' => 'private failure details'], 503);
        });
        $this->post($this->url . '/sync-naans', ['naans' => [$this->naan->id, $other->id]])
            ->assertRedirect($this->url . '/add-naans')->assertSessionHas('code', 'warning');
        $this->assertSame(['01234'], $this->authority->naans()->pluck('naan')->all());
        $this->get($this->url . '/add-naans')->assertOk()->assertDontSee('private failure details')
            ->assertViewHas('availableNaans', fn ($list) => $list->pluck('naan')->all() === ['12345']);
    }

    public function test_lost_response_is_reconciled_without_reposting_even_on_a_later_submit(): void
    {
        $posts = 0;
        Http::fake(function ($request) use (&$posts) {
            if ($request->method() === 'POST') {
                $posts++;
                throw new ConnectionException('lost reply');
            }
            return Http::response($this->registry($posts ? ['01234'] : []));
        });
        $this->postJson($this->url . '/authorize-naan', ['naan' => '01234'])->assertOk()->assertJson(['success' => true]);
        $this->assertDatabaseCount('authority_naan', 1);
        $this->post($this->url . '/sync-naans', ['naans' => [$this->naan->id]])->assertSessionHas('code', 'success');
        $this->assertDatabaseCount('authority_naan', 1);
        $this->assertSame(1, $posts);
    }

    public function test_uncertain_reply_and_failed_read_remain_unconfirmed_until_explicit_retry(): void
    {
        Http::fakeSequence()->push($this->registry([]))->push(['status' => 'error'])->push([], 503)
            ->push($this->registry(['01234']));
        $this->postJson($this->url . '/authorize-naan', ['naan' => '01234'])->assertStatus(503)->assertJson(['success' => false]);
        $this->assertDatabaseCount('authority_naan', 0);
        $this->postJson($this->url . '/authorize-naan', ['naan' => '01234'])->assertOk();
        $this->assertDatabaseCount('authority_naan', 1);
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'));
    }

    public function test_old_local_link_is_selectable_without_automatic_repair(): void
    {
        $this->authority->naans()->attach($this->naan);
        Http::fakeSequence()->push($this->registry([]))->push($this->registry([]))->push([], 403);
        $this->get($this->url . '/add-naans')->assertOk()->assertSeeText('01234');
        $this->postJson($this->url . '/authorize-naan', ['naan' => '01234'])->assertForbidden();
        $this->assertDatabaseCount('authority_naan', 1);
    }

    public function test_registry_change_during_authorization_cannot_link_a_different_number(): void
    {
        Http::fake(function ($request) {
            if ($request->method() === 'GET') {
                return Http::response($this->registry([]));
            }
            $this->naan->update(['naan' => '98765']);
            return Http::response(['status' => 'success']);
        });
        $this->postJson($this->url . '/authorize-naan', ['naan' => '01234'])->assertStatus(409);
        $this->assertDatabaseCount('authority_naan', 0);
    }

    public function test_only_the_linked_number_is_immutable_for_registry_editors(): void
    {
        $this->actingAs(User::create([
            'profile' => 3, 'name' => 'Operator', 'email' => 'operator@example.org', 'password' => bcrypt('test'),
        ]));
        $url = '/dashboard/naan/' . $this->naan->id;
        $this->put($url, ['naan' => '12345', 'organization_name' => 'First'])->assertSessionHasNoErrors();
        $this->authority->naans()->attach($this->naan);
        $this->get($url . '/edit')->assertOk()->assertSeeText('This number is linked');
        $this->put($url, ['naan' => '98765', 'organization_name' => 'Invalid'])->assertSessionHasErrors('naan');
        $this->put($url, ['naan' => '12345', 'organization_name' => 'Updated'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('naans', ['id' => $this->naan->id, 'naan' => '12345', 'organization_name' => 'Updated']);
    }
}
