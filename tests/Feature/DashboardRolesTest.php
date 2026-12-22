<?php

namespace Tests\Feature;

use App\Models\Authority;
use App\Models\Naan;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class DashboardRolesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'services.dark.block_explorer_url' => 'https://explorer.example.org/',
            'services.dark.grafana_url' => 'https://grafana.example.org',
            'services.dark.prometheus_url' => 'https://prometheus.example.org',
        ]);
        $this->artisan('migrate')->assertExitCode(0);
        Http::fake([
            'http://admin.test/api/v1/admin/authority/*' => fn ($request) => Http::response([
                'uuid' => basename($request->url()), 'balance_eth' => '8.25',
                'wallet_address' => '0x' . str_repeat('a', 40), 'naans' => ['01234'],
            ]),
            '*' => Http::response([]),
        ]);
    }

    private function account(int $profile): User
    {
        return User::create([
            'name' => 'Test account',
            'email' => uniqid('member') . '@example.org',
            'profile' => $profile,
            'password' => bcrypt('test-password'),
        ]);
    }

    public function test_user_pagination_preserves_the_public_prefix_and_only_the_search_term(): void
    {
        URL::forceRootUrl('https://dashboard.example.org/admin');
        URL::forceScheme('https');
        config(['pagination.default' => 2]);
        $this->actingAs($this->account(0));
        foreach (['A&B 1', 'A&B 2', 'A&B 3', 'Other'] as $name) {
            $this->account(2)->update(['name' => $name]);
        }

        $internal = 'http://internal.test/dashboard/users';
        $public = 'https://dashboard.example.org/admin/dashboard/users';
        $this->get($internal . '?s=A%26B&extra=omit')->assertOk()
            ->assertSee($public . '?s=A%26B&page=2')->assertDontSee('extra=omit')
            ->assertSeeText('A&B 1')->assertDontSeeText('A&B 3');
        $this->get($internal . '?s=A%26B&page=2')->assertOk()
            ->assertSee($public . '?s=A%26B&page=1')->assertSeeText('A&B 3')
            ->assertDontSeeText('Other')->assertViewHas('users', fn ($users) => $users->total() === 3);
        $this->get($internal)->assertOk()->assertSee($public . '?page=2');
        $this->get($internal . '?s=0')->assertOk()->assertSeeText('No users found.');
        Http::assertNothingSent();
    }

    public function test_authority_pagination_uses_the_public_route_in_both_directions(): void
    {
        URL::forceRootUrl('https://dashboard.example.org/admin');
        URL::forceScheme('https');
        config(['pagination.default' => 2]);
        $this->actingAs($this->account(2));
        foreach (['Alpha', 'Bravo', 'Charlie'] as $name) {
            Authority::create(['name' => $name, 'responsible' => 'Contact', 'email' => "$name@example.org"]);
        }
        $internal = 'http://internal.test/dashboard/authorities';
        $public = 'https://dashboard.example.org/admin/dashboard/authorities';
        $this->get($internal)->assertOk()->assertSee($public . '?page=2')
            ->assertSeeText('Alpha')->assertDontSeeText('Charlie');
        $this->get($internal . '?page=2')->assertOk()->assertSee($public . '?page=1')
            ->assertSeeText('Charlie')->assertDontSeeText('Alpha');
        Http::assertNothingSent();
    }

    // Use persisted IDs here so renumbering an enum cannot silently grant access.
    public function profiles(): array
    {
        return [
            'administrator' => [0, true, true],
            'operator' => [3, true, false],
            'viewer' => [2, false, false],
            'legacy institution' => [1, false, false],
        ];
    }

    /** @dataProvider profiles */
    public function test_every_route_has_the_expected_server_side_gate(int $profile, bool $operate, bool $admin): void
    {
        $user = $this->account($profile);
        $read = [
            'home.index', 'authorities.index', 'authorities.show', 'authorities.apiData',
            'naans.index',
            'arks.index', 'arks.api.recent', 'arks.api.count', 'arks.api.metadata',
            'settings.index', 'settings.update', 'settings.changeMenu',
            'workers.index', 'workers.apiData',
            'tests.api_health', 'tests.check_apis',
        ];
        $operations = [
            'naans.create', 'naans.store', 'naans.edit', 'naans.update',
            'workers.errors', 'workers.errors.apiData',
        ];

        $count = 0;
        foreach (Route::getRoutes() as $route) {
            if (explode('/', $route->uri())[0] !== 'dashboard') {
                continue;
            }

            $name = $route->getName();
            $middleware = $route->gatherMiddleware();
            $this->assertContains('auth', $middleware, $name);
            $gates = preg_grep('/^can:/', $middleware);
            $this->assertCount(1, $gates, $name);
            $allowed = $admin || in_array($name, $read, true) || ($operate && in_array($name, $operations, true));
            $this->assertSame($allowed, $user->can(substr(reset($gates), 4)), $name);
            $count++;
        }
        $this->assertSame(45, $count);
    }

    /** @dataProvider profiles */
    public function test_navigation_and_pages_match_the_profile(int $profile, bool $operate, bool $admin): void
    {
        $this->actingAs($this->account($profile));
        $this->get('/dashboard')->assertOk()->assertSee('href="https://explorer.example.org/"', false);
        $pages = ['settings', 'naans', 'authorities', 'arks',
            'workers', 'tests/api-health'];
        foreach ($pages as $path) {
            $this->get('/dashboard/' . $path)->assertOk();
        }
        foreach (['users', 'user/create', 'authority/create', 'master-wallet'] as $path) {
            $this->get('/dashboard/' . $path)->assertStatus($admin ? 200 : 403);
        }
        foreach (['naan/create', 'workers/errors'] as $path) {
            $this->get('/dashboard/' . $path)->assertStatus($operate ? 200 : 403);
        }

        $menu = $this->get('/dashboard/authorities');
        $menu->assertSeeTextInOrder(['Home', 'REGISTRY', 'Authorities', 'NAANs',
            'OPERATIONS', 'Workers', 'Published ARKs', 'dARK Liveness', 'PROFILE', 'My profile']);
        if ($admin) {
            $menu->assertSeeText('ADMINISTRATION');
        } else {
            $menu->assertDontSeeText('ADMINISTRATION');
        }
        $health = $this->get('/dashboard/tests/api-health');
        $naan = $this->get('/dashboard/naans');
        if ($admin) {
            $menu->assertSeeText('New authority')->assertSeeText('Users')->assertSeeText('Master Wallet');
        } else {
            $menu->assertDontSeeText('New authority')->assertDontSeeText('Users')->assertDontSeeText('Master Wallet');
        }
        if ($operate) {
            $health->assertSeeText('Grafana')->assertSeeText('Prometheus');
            $naan->assertSeeText('New NAAN');
        } else {
            $health->assertDontSeeText('Grafana')->assertDontSeeText('Prometheus');
            $naan->assertDontSeeText('New NAAN');
        }
    }

    public function sidebarPages(): array
    {
        return [
            ['', '', 'Home'],
            ['/authority/create', '/authorities', 'Authorities'],
            ['/naan/create', '/naans', 'NAANs'],
            ['/workers/errors', '/workers', 'Workers'],
            ['/arks', '/arks', 'Published ARKs'],
            ['/tests/api-health', '/tests/api-health', 'dARK Liveness'],
            ['/master-wallet', '/master-wallet', 'Master Wallet'],
            ['/user/create', '/users', 'Users'],
            ['/settings', '/settings', 'My profile'],
        ];
    }

    /** @dataProvider sidebarPages */
    public function test_sidebar_highlights_one_public_link_behind_a_gateway(
        string $path, string $link, string $label
    ): void {
        URL::forceRootUrl('http://gateway.test/admin');
        $this->actingAs($this->account(0));
        $response = $this->get('http://internal.test/dashboard' . $path)->assertOk();

        $document = new \DOMDocument();
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $active = (new \DOMXPath($document))->query(
            "//aside//nav//a[contains(concat(' ', normalize-space(@class), ' '), ' active ')]"
        );
        $this->assertCount(1, $active);
        $this->assertSame($label, trim($active[0]->textContent));
        $this->assertSame('http://gateway.test/admin/dashboard' . $link, $active[0]->getAttribute('href'));
    }

    /** @dataProvider profiles */
    public function test_network_routes_are_absent_and_local_records_untouched(int $profile): void
    {
        $this->actingAs($this->account($profile));
        $authority = Authority::create(['name' => 'Example', 'responsible' => 'Contact', 'email' => 'a@example.org']);
        $row = ['authority_id' => $authority->id, 'url' => 'https://node.example.org/'];
        $id = DB::table('blockchains')->insertGetId($row);

        foreach (['blockchains', 'blockchains/master-wallet-data', 'blockchain/create', "blockchain/edit/$id"] as $path) {
            $this->get('/dashboard/' . $path)->assertNotFound();
        }
        $this->postJson('/dashboard/blockchain/create', $row)->assertNotFound();
        $this->putJson("/dashboard/blockchain/$id", ['url' => 'changed'])->assertNotFound();
        $this->deleteJson("/dashboard/blockchain/destroy/$id")->assertNotFound();
        $this->assertDatabaseCount('blockchains', 1);
        $this->assertDatabaseHas('blockchains', $row + ['id' => $id]);
        Http::assertNothingSent();
    }

    public function test_latest_block_has_no_link_when_the_explorer_is_unset(): void
    {
        config(['services.dark.block_explorer_url' => null]);
        $this->actingAs($this->account(0));
        $this->get('/dashboard')->assertOk()->assertSeeText('Latest block')->assertDontSeeText('Block Explorer');
    }

    /** @dataProvider profiles */
    public function test_log_and_backup_endpoints_are_absent_for_every_profile(int $profile): void
    {
        $this->actingAs($this->account($profile));
        $this->get('/dashboard/blockchain/logs')->assertNotFound();
        $this->getJson('/dashboard/blockchain/logs/fetch')->assertNotFound();
        $this->get('/dashboard/blockchain/backup-blockchain')->assertNotFound();
        Http::assertNothingSent();
    }

    /** @dataProvider profiles */
    public function test_server_resources_are_retired_without_losing_historical_samples(int $profile): void
    {
        $sample = ['disk_total_gb' => 80, 'disk_used_gb' => 30, 'disk_available_gb' => 50];
        DB::table('server_resource_histories')->insert($sample);
        $this->actingAs($this->account($profile));
        $this->get('/dashboard/tests/api-health')->assertOk()
            ->assertDontSeeText('Server Resources')->assertDontSee('dashboard/server-resources');
        $this->get('/dashboard/server-resources')->assertNotFound();
        $this->getJson('/dashboard/server-resources/api-data')->assertNotFound();
        $this->assertDatabaseCount('server_resource_histories', 1);
        $this->assertDatabaseHas('server_resource_histories', $sample);
        Http::assertNothingSent();
    }

    public function test_disk_capture_is_neither_registered_nor_scheduled(): void
    {
        $this->assertArrayNotHasKey('server:record-disk-space', Artisan::all());
        foreach (app(Schedule::class)->events() as $event) {
            $this->assertStringNotContainsString('server:record-disk-space', (string) $event->command);
        }
    }

    /** @dataProvider profiles */
    public function test_platform_test_runner_is_absent_for_every_profile(int $profile): void
    {
        $this->actingAs($this->account($profile));
        $this->get('/dashboard/tests/api-health')->assertOk()->assertDontSeeText('Server Tests');
        $this->get('/dashboard/tests')->assertNotFound();
        $this->postJson('/dashboard/tests/run')->assertNotFound();
        $this->get('/dashboard/tests/download')->assertNotFound();
        Http::assertNothingSent();
        $this->assertDatabaseCount('authorities', 0);
        $this->assertDatabaseCount('naans', 0);
    }

    /** @dataProvider profiles */
    public function test_retired_accounts_are_unreachable_and_historical_rows_remain_intact(int $profile): void
    {
        $this->actingAs($this->account($profile));
        $authority = Authority::create(['name' => 'Example', 'responsible' => 'Contact', 'email' => 'a@example.org']);
        $archived = ['authority_id' => $authority->id, 'private_key' => 'synthetic-legacy-marker'];
        $id = DB::table('accounts')->insertGetId($archived);

        foreach (['accounts', 'account/create', 'account/create/1', "account/edit/$id", "account/wallet/$id",
            "account/card-profile/$id", 'account/transfer-funds', "account/balance/$id"] as $path) {
            $this->getJson('/dashboard/' . $path)->assertNotFound();
        }
        $this->postJson('/dashboard/account/create')->assertNotFound();
        $this->postJson('/dashboard/account/manager')->assertNotFound();
        $this->putJson("/dashboard/account/$id")->assertNotFound();
        $this->deleteJson("/dashboard/account/destroy/$id")->assertNotFound();
        Http::assertNothingSent();

        $this->get('/dashboard/authority/' . $authority->id)->assertOk()
            ->assertDontSee('synthetic-legacy-marker')
            ->assertViewHas('authority', fn ($record) => !$record->relationLoaded('account'));
        $this->assertDatabaseHas('accounts', $archived + ['id' => $id]);
    }

    /** @dataProvider profiles */
    public function test_local_ark_routes_are_retired_without_modifying_historical_rows(int $profile): void
    {
        $this->actingAs($this->account($profile));
        $contact = ['name' => 'Example', 'responsible' => 'Contact', 'email' => 'a@example.org'];
        $authority = Authority::create($contact);
        $institutionId = DB::table('institutions')->insertGetId($contact + ['authority_id' => $authority->id]);
        $row = ['institution_id' => $institutionId, 'what' => 'archived-form', 'contact' => 'old@example.org'];
        $id = DB::table('arks')->insertGetId($row);

        foreach (['create-ark', "create-ark/$institutionId", "edit/$id", 'txt', "$id/json", 'json/all'] as $path) {
            $this->getJson('/dashboard/ark/' . $path)->assertNotFound();
        }
        $this->postJson('/dashboard/ark/create-ark', $row)->assertNotFound();
        $this->putJson("/dashboard/ark/update/$id", ['what' => 'replaced'])->assertNotFound();
        $this->deleteJson("/dashboard/ark/destroy/$id")->assertNotFound();

        $this->get('/dashboard/arks')->assertOk()->assertViewIs('dashboard.arks.index')
            ->assertSeeText('Recent ARK publications')->assertSeeText('Current metadata')
            ->assertSee('loadRecentArks()')->assertDontSeeText('EXPORT JSON')
            ->assertDontSeeText('archived-form')->assertDontSeeText('old@example.org');
        Http::assertNothingSent();
        $this->assertDatabaseCount('arks', 1);
        $this->assertDatabaseHas('arks', $row + ['id' => $id]);
    }

    public function test_unrecognized_profiles_cannot_open_the_dashboard(): void
    {
        $this->getJson('/dashboard')->assertUnauthorized();
        $this->actingAs($this->account(99));
        foreach (['', '/users', '/workers/errors'] as $path) {
            $this->getJson('/dashboard' . $path)->assertForbidden();
        }
    }

    public function test_non_admins_cannot_modify_authorities_even_through_indirect_actions(): void
    {
        $authority = Authority::create(['name' => 'Example', 'responsible' => 'Contact', 'email' => 'a@example.org']);
        $naan = Naan::create(['naan' => '12345', 'organization_name' => 'Example']);
        $base = '/dashboard/authority/' . $authority->id;
        foreach ([1, 2, 3] as $profile) {
            $this->actingAs($this->account($profile));
            $this->get($base)->assertOk()->assertDontSeeText('Complete registration')
                ->assertDontSeeText('Edit details')->assertDontSeeText('Add NAANs');
            $this->postJson('/dashboard/authority/create', ['name' => 'Another'])->assertForbidden();
            $this->postJson('/dashboard/user/create')->assertForbidden();
            $this->putJson($base . '/client-key')->assertForbidden();
            foreach (['register', 'deactivate', 'sync-naans', 'authorize-naan', 'fund', 'transfer-pids'] as $action) {
                $this->postJson($base . '/' . $action, ['naans' => [$naan->id]])->assertForbidden();
            }
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('authorities', 1);
        $this->assertDatabaseCount('authority_naan', 0);
        $this->assertDatabaseCount('users', 3);
    }

    public function test_viewing_an_authority_reads_the_live_balance_without_writing_history(): void
    {
        config(['services.dark.admin_api_url' => 'http://admin.test']);
        $authority = Authority::create(['name' => 'Example', 'responsible' => 'Contact', 'email' => 'a@example.org']);
        $url = '/dashboard/authority/' . $authority->id . '/api-data';
        $history = ['authority_id' => $authority->id, 'balance' => 14];
        DB::table('authority_balance_histories')->insert($history);
        foreach ([0, 1, 2, 3] as $profile) {
            $this->actingAs($this->account($profile))->getJson($url)->assertOk()
                ->assertExactJson([
                    'balance' => '8.2500 dark', 'wallet_address' => '0x' . str_repeat('a', 40),
                    'naans_count' => 1, 'naans' => ['01234'],
                ]);
            $this->assertNull($authority->fresh()->wallet_address);
            $this->assertDatabaseCount('authority_balance_histories', 1);
            $this->assertDatabaseHas('authority_balance_histories', $history);
        }
        Http::assertSentCount(4);
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && $request->url() === 'http://admin.test/api/v1/admin/authority/' . $authority->id);
    }

    /** @dataProvider profiles */
    public function test_liveness_only_sends_the_eight_configured_read_probes(int $profile, bool $operate): void
    {
        $urls = [
            'services.dark.rpc_url' => 'http://rpc.test/',
            'services.dark.liveness_url' => 'http://rpc.test/liveness',
            'services.dark.admin_api_url' => 'http://admin.test/',
            'services.dark.minter_api_url' => 'http://minter.test',
            'services.dark.resolver_api_url' => 'http://resolver.test',
            'services.dark.store_api_url' => 'http://store.test',
            'services.dark.ipfs_api_url' => 'http://kubo.test',
            'services.dark.cluster_api_url' => 'http://cluster.test',
        ];
        config($urls);
        $this->actingAs($this->account($profile));
        $page = $this->get('/dashboard/tests/api-health')->assertOk()
            ->assertSeeText('Refresh Status')->assertDontSee('edit-url-btn')->assertDontSee('update-url');
        $this->postJson('/dashboard/tests/api-health/update-url', [
            'env_key' => 'ADMIN_API_BASE_URL', 'url' => 'http://unexpected.test',
        ])->assertNotFound();
        Http::assertNothingSent();

        $response = $this->postJson('/dashboard/tests/api-health/check', [
            'url' => 'http://unexpected.test', 'method' => 'POST', 'body' => ['change' => true],
        ])->assertOk()->assertJsonCount(8);

        foreach ($urls as $url) {
            if ($operate) {
                $page->assertSee('<small>' . $url . '</small>', false);
            } else {
                $page->assertDontSee($url);
            }
        }
        foreach ($response->json() as $row) {
            $this->assertSame($operate, array_key_exists('url', $row));
        }

        Http::assertSentCount(8);
        foreach ([
            'http://rpc.test/liveness', 'http://admin.test/api/v1/admin/status',
            'http://minter.test/health', 'http://resolver.test/health', 'http://store.test/health',
            'http://cluster.test/id',
        ] as $url) {
            Http::assertSent(function ($request) use ($url) {
                return $request->method() === 'GET' && $request->url() === $url;
            });
        }
        Http::assertSent(function ($request) {
            return $request->method() === 'POST' && $request->url() === 'http://rpc.test'
                && $request->data() === ['jsonrpc' => '2.0', 'method' => 'eth_blockNumber', 'params' => [], 'id' => 1];
        });
        Http::assertSent(function ($request) {
            return $request->method() === 'POST' && $request->url() === 'http://kubo.test/api/v0/id'
                && $request->data() === [];
        });
    }

    public function test_missing_health_urls_do_not_trigger_requests(): void
    {
        config(['services.dark' => []]);
        $this->actingAs($this->account(2));
        $response = $this->postJson('/dashboard/tests/api-health/check')->assertOk();
        Http::assertNothingSent();
        $this->assertCount(8, $response->json());
        foreach ($response->json() as $row) {
            $this->assertSame('warning', $row['status']);
            $this->assertArrayNotHasKey('url', $row);
        }
    }

    public function test_authority_pages_read_only_active_overviews_without_querying_retired_tables(): void
    {
        URL::forceRootUrl('http://gateway.test/admin');
        config(['services.dark.admin_api_url' => 'http://admin.test']);
        $this->actingAs($this->account(0));
        $contact = ['responsible' => 'Contact', 'email' => 'a@example.org'];
        $active = Authority::create(['name' => 'Active', 'status' => 'active'] + $contact);
        $pending = Authority::create(['name' => 'Pending'] + $contact);
        $url = route('authorities.apiData', $active);
        DB::enableQueryLog();
        $this->get('http://internal.test/dashboard/authorities')->assertOk()
            ->assertSee('data-overview="' . $url . '"', false)
            ->assertDontSee(route('authorities.apiData', $pending));
        $this->get('http://internal.test/dashboard/authority/' . $active->id)->assertOk()
            ->assertSee(json_encode($url), false)->assertDontSee('Chart.bundle');
        $this->getJson('http://internal.test/dashboard/authority/' . $active->id . '/api-data')
            ->assertOk()->assertJson(['naans_count' => 1]);
        $queries = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();
        $this->assertStringNotContainsString('institutions', $queries);
        $this->assertStringNotContainsString('authority_balance_histories', $queries);
        $this->assertDoesNotMatchRegularExpression('/^(insert|update|delete)\b/im', $queries);
    }

    public function test_institution_access_check_is_not_registered(): void
    {
        // A 404 alone could also be a rejection by a credential handler.
        $this->assertFalse(Route::has('networks.checking_acess'));
        $this->getJson('/api/network-checking-acess?id=1&code=example')->assertNotFound();
        $this->actingAs($this->account(0));
        $this->getJson('/api/network-checking-acess?id=1&code=example')->assertNotFound();
        Http::assertNothingSent();
    }

    /** @dataProvider profiles */
    public function test_registry_only_exposes_authorities_and_naans_and_keeps_stored_rows(int $profile): void
    {
        $this->actingAs($this->account($profile));
        $authority = Authority::create([
            'name' => 'Registry', 'responsible' => 'Contact', 'email' => 'a@example.org', 'status' => 'active',
        ]);
        $row = [
            'authority_id' => $authority->id, 'name' => 'Archived library', 'email' => 'old@example.org',
            'responsible' => 'Librarian', 'latitude' => '0', 'longitude' => '-40', 'status' => '3',
        ];
        $id = DB::table('institutions')->insertGetId($row);
        $this->get('/dashboard/institutions')->assertNotFound();
        $this->get('/dashboard/institution/create')->assertNotFound();
        $this->postJson('/dashboard/institution/create', $row)->assertNotFound();
        $this->get("/dashboard/institution/edit/$id")->assertNotFound();
        $this->putJson("/dashboard/institution/$id", ['name' => 'Replacement'])->assertNotFound();
        $this->deleteJson("/dashboard/institution/destroy/$id")->assertNotFound();
        $this->getJson("/dashboard/authority/$authority->id/balance-history")->assertNotFound();
        $this->get('/dashboard/authorities')->assertOk()->assertDontSeeText('Institutions')
            ->assertSee('data-overview="' . route('authorities.apiData', $authority) . '"', false);
        $this->get('/dashboard/authority/' . $authority->id)->assertOk()
            ->assertSeeText('NAAN permissions')->assertSeeText('Current balance')
            ->assertDontSee('institution/create')->assertDontSee('balanceChart')->assertDontSee('balance-history')
            ->assertDontSeeText('Archived library')->assertDontSee('leaflet');
        $this->assertDatabaseCount('institutions', 1);
        $this->assertDatabaseHas('institutions', ['id' => $id] + $row);
    }

    public function test_delete_dialog_uses_route_bound_targets_and_only_submits_csrf_and_method(): void
    {
        URL::forceRootUrl('http://gateway.test/admin');
        $admin = $this->account(0);
        $member = $this->account(2);
        $this->actingAs($admin)->post('http://internal.test/dashboard/naans', ['naan' => '12345', 'organization_name' => 'Example'])
            ->assertRedirect();
        $naan = Naan::firstOrFail();

        foreach ([
            'users' => [route('users.destroy', $member), 'user ' . $member->email],
            'naans' => [route('naans.destroy', $naan), 'NAAN 12345'],
        ] as $page => [$url, $label]) {
            $response = $this->get('http://internal.test/dashboard/' . $page)->assertOk();
            $document = new \DOMDocument();
            $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
            $html = new \DOMXPath($document);
            $button = $html->query("//button[@data-target='#confirm-delete' and @data-delete-url='$url']");
            $this->assertCount(1, $button);
            $this->assertSame($label, $button[0]->getAttribute('data-delete-label'));
            $forms = $html->query("//div[@id='confirm-delete']//form");
            $this->assertCount(1, $forms);
            $this->assertFalse($forms[0]->hasAttribute('action'));
            $this->assertCount(1, $html->query(".//button[@type='submit' and @disabled]", $forms[0]));
            $this->assertCount(2, $html->query('.//input', $forms[0]));
            $this->assertSame(session()->token(), $html->evaluate("string(.//input[@name='_token']/@value)", $forms[0]));
            $this->assertSame('DELETE', $html->evaluate("string(.//input[@name='_method']/@value)", $forms[0]));
        }

        $this->actingAs($member)->get('http://internal.test/dashboard/naans')->assertOk()->assertDontSee('data-delete-url', false);
    }

    public function test_operator_can_maintain_local_naans_but_cannot_delete_them(): void
    {
        $data = ['naan' => '12345', 'organization_name' => 'Example'];
        $this->actingAs($this->account(3))->post('/dashboard/naans', $data)->assertRedirect();
        $naan = Naan::firstOrFail();
        $data['organization_name'] = 'Changed';
        $this->put('/dashboard/naan/' . $naan->id, $data)->assertRedirect();
        $this->deleteJson('/dashboard/naan/destroy/' . $naan->id)->assertForbidden();
        $this->actingAs($this->account(2))->putJson('/dashboard/naan/' . $naan->id, $data)->assertForbidden();
        $this->postJson('/dashboard/naans', $data)->assertForbidden();
        $this->assertDatabaseHas('naans', $data);
        Http::assertNothingSent();
    }

    /** @dataProvider profiles */
    public function test_personal_settings_cannot_grant_privileges_or_target_other_accounts(int $profile): void
    {
        $member = $this->account($profile);
        $other = $this->account(2);
        $this->actingAs($member);
        $this->get('/dashboard/settings')->assertOk()->assertDontSee('name="profile"', false);
        $data = ['name' => 'Changed', 'email' => $member->email];
        $this->putJson('/dashboard/settings/' . $other->id, $data)->assertForbidden();
        $this->putJson('/dashboard/settings/' . $member->id, $data + ['profile' => 0])->assertForbidden();
        $this->put('/dashboard/settings/' . $member->id, $data + ['last_login_ip' => 'invalid'])->assertRedirect();
        $this->assertDatabaseHas('users', ['id' => $member->id, 'name' => 'Changed',
            'profile' => $profile, 'last_login_ip' => null]);
        $this->assertSame('Test account', $other->fresh()->name);
        $this->put('/dashboard/settings/' . $member->id, $data + [
            'password' => 'new-test-password', 'password_confirmation' => 'new-test-password',
        ])->assertRedirect();
        $this->assertTrue(password_verify('new-test-password', $member->fresh()->password));
    }

    /** @dataProvider profiles */
    public function test_profiles_ignore_existing_pictures_and_preserve_their_data(int $profile): void
    {
        $member = $this->account($profile);
        $disk = Storage::fake('public');
        $disk->put('sample.png', 'original bytes');
        $file = ['name' => 'sample.png', 'size' => 14, 'extension' => 'png',
            'path' => '/', 'type' => 'image/png', 'highlight' => 1];
        $id = DB::table('files')->insertGetId($file);
        $link = ['user_id' => $member->id, 'file_id' => $id];
        DB::table('file_user')->insert($link);

        $this->actingAs($member);
        DB::enableQueryLog();
        $this->get('/dashboard/settings')->assertOk()
            ->assertSeeText($member->name)->assertSeeText($member->profile_description)
            ->assertDontSee('sample.png')->assertDontSee('user-default.png')
            ->assertDontSee('type="file"', false)->assertDontSee('loadingoverlay');
        $this->put('/dashboard/settings/' . $member->id, ['name' => 'Updated', 'email' => $member->email])
            ->assertRedirect(route('settings.index'));
        $this->putJson("/dashboard/image/$member->id/upload")->assertNotFound();
        $this->deleteJson("/dashboard/image/destroy/$id")->assertNotFound();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        $this->assertDoesNotMatchRegularExpression('/\b(files|file_user)\b/i', implode("\n", $queries));

        $this->assertDatabaseHas('users', ['id' => $member->id, 'name' => 'Updated']);
        $this->assertDatabaseHas('files', ['id' => $id] + $file);
        $this->assertDatabaseHas('file_user', $link);
        $this->assertSame('original bytes', $disk->get('sample.png'));
    }

    public function test_administrator_assigns_profiles_without_removing_the_last_administrator(): void
    {
        $admin = $this->account(0);
        $legacy = $this->account(1);
        $this->actingAs($admin);
        $this->get('/dashboard/user/create')->assertOk()->assertSeeTextInOrder(['Viewer', 'Operator', 'Administrator']);
        $this->get('/dashboard/user/edit/' . $legacy->id)->assertOk()->assertSeeText('Viewer');
        $url = '/dashboard/user/' . $admin->id;
        $data = ['name' => 'Member', 'email' => $admin->email, 'profile' => 3];
        $this->putJson($url, $data)->assertForbidden();
        $this->deleteJson('/dashboard/user/destroy/' . $admin->id)->assertForbidden();
        $this->assertSame(0, $admin->fresh()->profile);
        $url = '/dashboard/user/' . $legacy->id;
        $data['email'] = $legacy->email;
        foreach ([1, -1, 4, 'admin'] as $invalid) {
            $this->putJson($url, ['profile' => $invalid] + $data)->assertStatus(422);
        }
        $this->put($url, $data)->assertRedirect();
        $this->assertSame(3, $legacy->fresh()->profile);
        $this->put($url, ['profile' => 0] + $data)->assertRedirect();
        $this->delete('/dashboard/user/destroy/' . $admin->id)->assertRedirect();
        $this->assertDatabaseCount('users', 1);
        $this->assertSame(0, $legacy->fresh()->profile);
    }
}
