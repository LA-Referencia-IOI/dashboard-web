<?php

namespace Tests\Feature;

use App\Models\Authority;
use App\Models\Naan;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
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

    public function test_confirmed_permission_can_be_linked_after_database_recovery_without_another_post(): void
    {
        DB::statement("CREATE TRIGGER reject_link BEFORE INSERT ON authority_naan
            BEGIN SELECT RAISE(ABORT, 'private database error'); END");
        Http::fakeSequence()->push($this->registry([]))
            ->push(['status' => 'success', 'transaction_hash' => '0x' . str_repeat('a', 64)])
            ->push($this->registry(['01234']));

        $this->postJson($this->url . '/authorize-naan', ['naan' => '01234'])
            ->assertStatus(503)->assertJson(['success' => false])
            ->assertSee('Authorization confirmed, local link unconfirmed: 01234')
            ->assertDontSee('private database error')->assertDontSee('INSERT');
        $this->assertDatabaseCount('authority_naan', 0);
        DB::statement('DROP TRIGGER reject_link');
        $this->postJson($this->url . '/authorize-naan', ['naan' => '01234'])
            ->assertOk()->assertJson(['success' => true]);
        $this->assertDatabaseCount('authority_naan', 1);
        Http::assertSentCount(3);
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'));
    }

    public function test_batch_reports_each_outcome_and_keeps_linking_after_one_local_failure(): void
    {
        $second = Naan::create(['naan' => '01235', 'organization_name' => 'Second']);
        $third = Naan::create(['naan' => '01236', 'organization_name' => 'Third']);
        $fourth = Naan::create(['naan' => '01237', 'organization_name' => 'Fourth']);
        DB::statement("CREATE TRIGGER reject_second BEFORE INSERT ON authority_naan
            WHEN NEW.naan_id = {$second->id} BEGIN SELECT RAISE(ABORT, 'private database error'); END");
        $authorized = [];
        Http::fake(function ($request) use (&$authorized) {
            if ($request->method() === 'GET') {
                return Http::response($this->registry($authorized));
            }
            if ($request['naan'] === '01236') {
                return Http::response([], 403);
            }
            $authorized[] = $request['naan'];
            return Http::response(['status' => 'success']);
        });

        $this->post($this->url . '/sync-naans', ['naans' => [$this->naan->id, $second->id, $third->id, $fourth->id]])
            ->assertRedirect($this->url . '/add-naans')->assertSessionHas('code', 'warning');
        $this->assertSame(['01234', '01237'], $this->authority->naans()->orderBy('naan')->pluck('naan')->all());
        $this->get($this->url . '/add-naans')->assertOk()
            ->assertSeeText('Authorized and linked: 01234, 01237.')
            ->assertSeeText('Authorization confirmed, local link unconfirmed: 01235.')
            ->assertSeeText('Authorization unconfirmed: 01236.')
            ->assertDontSee('private database error')
            ->assertViewHas('availableNaans', fn ($list) => $list->pluck('naan')->all() === ['01235', '01236']);

        DB::statement('DROP TRIGGER reject_second');
        $this->post($this->url . '/sync-naans', ['naans' => [$second->id]])->assertSessionHas('code', 'success');
        $this->assertDatabaseCount('authority_naan', 3);
        $this->assertSame(['01234', '01235', '01237'], $authorized);
        $this->assertCount(4, Http::recorded(fn ($request) => $request->method() === 'POST'));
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
        $this->postJson($this->url . '/authorize-naan', ['naan' => '01234'])->assertStatus(409)
            ->assertSee('Authorization confirmed, local link unconfirmed: 01234')
            ->assertDontSee('98765');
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

    public function test_link_added_after_opening_the_list_prevents_deletion(): void
    {
        Http::fake();
        $delete = route('naans.destroy', $this->naan);
        $this->get(route('naans.index'))->assertOk()->assertSee($delete);
        $this->authority->naans()->attach($this->naan);

        $this->delete($delete)->assertRedirect(route('naans.index'))->assertSessionHasErrors('naan');
        $this->get(route('naans.index'))->assertOk()
            ->assertSeeText('NAAN 01234 cannot be deleted while linked to an authority.')
            ->assertDontSee($delete);
        $this->deleteJson($delete)->assertStatus(422)->assertJsonValidationErrors('naan');
        $this->assertDatabaseHas('naans', ['id' => $this->naan->id, 'naan' => '01234']);
        $this->assertDatabaseHas('authority_naan', [
            'authority_id' => $this->authority->id, 'naan_id' => $this->naan->id,
        ]);
        Http::assertNothingSent();
    }

    public function test_an_administrator_can_delete_only_the_unlinked_row_in_a_mixed_list(): void
    {
        Http::fake();
        $this->authority->update(['status' => 'disabled']);
        $this->authority->naans()->attach($this->naan);
        $other = Naan::create(['naan' => '00102', 'organization_name' => 'Other']);
        $this->get(route('naans.index'))->assertOk()
            ->assertSeeText('Linked to an authority')
            ->assertDontSee(route('naans.destroy', $this->naan))
            ->assertSee(route('naans.edit', $this->naan))
            ->assertSee(route('naans.destroy', $other));
        $this->delete(route('naans.destroy', $other))->assertRedirect(route('naans.index'))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('naans', ['id' => $other->id]);
        $this->assertDatabaseHas('naans', ['id' => $this->naan->id]);
        $this->assertDatabaseCount('authority_naan', 1);
        Http::assertNothingSent();
    }

    public function test_create_and_edit_use_the_same_form_with_their_own_method_and_defaults(): void
    {
        $this->get(route('naans.create'))->assertOk()->assertViewIs('dashboard.naan.form')
            ->assertSeeText('New NAAN')->assertSee('action="' . route('naans.store') . '"', false)
            ->assertDontSee('value="PUT"', false)->assertSee('value="active" selected', false);
        $this->post(route('naans.store'), [
            'naan' => '00123', 'organization_name' => 'Test', 'authority_id' => $this->authority->id,
            'id' => 999, 'status' => 'inactive', 'contact_email' => 'test@example.org',
        ])->assertSessionHasNoErrors();
        $created = Naan::where('naan', '00123')->firstOrFail();
        $this->assertNotEquals(999, $created->id);
        $this->assertDatabaseCount('authority_naan', 0);
        $this->get(route('naans.edit', $created))->assertOk()->assertViewIs('dashboard.naan.form')
            ->assertSeeText('Edit NAAN')->assertSee('action="' . route('naans.update', $created) . '"', false)
            ->assertSee('name="_method" value="PUT"', false)->assertSee('value="00123"', false)
            ->assertSee('value="inactive" selected', false)->assertSee('test@example.org');
    }

    public function test_both_forms_reject_duplicates_and_invalid_contact_fields(): void
    {
        $other = Naan::create(['naan' => '00999', 'organization_name' => 'Other']);
        $data = [
            'naan' => '01234', 'organization_name' => str_repeat('x', 256),
            'contact_email' => 'invalid', 'registered_at' => 'invalid', 'status' => null,
        ];
        $errors = array_keys($data);
        $this->postJson(route('naans.store'), $data)->assertStatus(422)->assertJsonValidationErrors($errors);
        $this->putJson(route('naans.update', $other), $data)->assertStatus(422)->assertJsonValidationErrors($errors);
        $this->assertDatabaseCount('naans', 2);
        $this->assertSame('00999', $other->fresh()->naan);
    }
}
