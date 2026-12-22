<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class DashboardAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'services.dark.rpc_url' => 'http://rpc.test',
        ]);
        $this->artisan('migrate')->assertExitCode(0);
    }

    private function administrator(): User
    {
        return User::create([
            'name' => 'Administrator',
            'email' => 'administrator@example.org',
            'profile' => 0,
            'password' => bcrypt('test-password'),
        ]);
    }

    public function test_registration_routes_are_disabled_and_password_reset_remains_available(): void
    {
        $this->assertFalse(Route::has('register'));
        $this->get('/register')->assertNotFound();
        $this->post('/register', [
            'name' => 'Visitor',
            'email' => 'visitor@example.org',
            'password' => 'test-password',
            'password_confirmation' => 'test-password',
        ])->assertNotFound();
        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
        $this->get('/login')->assertOk()->assertDontSee('/register');
        $this->get('/password/reset')->assertOk()->assertSeeText('Enter your email address');
    }

    public function test_administrator_can_still_create_an_account_from_users(): void
    {
        $this->actingAs($this->administrator());
        $this->get('/dashboard/user/create')->assertOk()->assertSeeText('Confirm password');
        $this->post('/dashboard/user/create', [
            'name' => 'Reader',
            'email' => 'reader@example.org',
            'profile' => 2,
            'password' => 'test-password',
            'password_confirmation' => 'test-password',
        ])->assertRedirect(route('users.index'))->assertSessionHas('message', 'User created.');
        $this->assertDatabaseHas('users', ['email' => 'reader@example.org', 'profile' => 2]);
    }

    public function test_user_form_requires_a_password_only_on_creation(): void
    {
        $this->actingAs($this->administrator());
        $data = ['name' => 'Member', 'email' => 'member@example.org', 'profile' => 2];
        $this->get('/dashboard/user/create')->assertOk()
            ->assertSee('action="' . route('users.store') . '"', false)
            ->assertSee('class="areyousure"', false)
            ->assertSeeInOrder(['name="profile"', '>Viewer</option>', '>Operator</option>', '>Administrator</option>'], false)
            ->assertDontSeeText('To change your password');
        $this->postJson('/dashboard/user/create', $data)->assertStatus(422)->assertJsonValidationErrors('password');

        $member = User::create($data + ['password' => bcrypt('original-password')]);
        $this->get('/dashboard/user/edit/' . $member->id)->assertOk()
            ->assertSee('action="' . route('users.update', $member) . '"', false)
            ->assertSee('name="_method" type="hidden" value="PUT"', false)
            ->assertSee('class="areyousure"', false)
            ->assertSee('value="' . $member->email . '"', false)
            ->assertSeeText('To change your password');
        $data['name'] = 'Updated member';
        $this->put('/dashboard/user/' . $member->id, $data + ['password' => ''])
            ->assertRedirect(route('users.index'));
        $this->assertSame($member->password, $member->fresh()->password);
        $this->assertDatabaseHas('users', $data);
    }

    public function test_login_keeps_the_gateway_prefix_and_requests_only_the_block_height(): void
    {
        // The gateway removes the prefix from the request path, but public URLs must retain it.
        $root = 'http://gateway.test:18081/admin';
        URL::forceRootUrl($root);
        $this->withHeaders([
            'X-Forwarded-Host' => 'gateway.test:18081',
            'X-Forwarded-Port' => '18081',
            'X-Forwarded-Proto' => 'http',
            'X-Forwarded-Prefix' => '/admin',
        ]);
        $user = $this->administrator();
        Http::fake(['*' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => '0x400'])]);

        $this->get('http://internal.test/login')->assertOk()
            ->assertSee('lang="en"', false)
            ->assertSee('action="' . $root . '/login"', false)
            ->assertSeeText('Password')->assertSeeText('Sign In')
            ->assertSee('Signing in…')->assertDontSee('Senha');

        // Use the token from the rendered form with the real CSRF middleware enabled.
        $this->app['env'] = 'local';
        $this->post('http://internal.test/login', [
            '_token' => session()->token(),
            'email' => $user->email, 'password' => 'test-password',
        ])->assertRedirect($root . '/dashboard');
        $this->assertAuthenticatedAs($user);
        $this->get('http://internal.test/dashboard')->assertOk()
            ->assertSeeText('1,024')->assertSee($root . '/dashboard/workers');
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === 'http://rpc.test'
            && $request['method'] === 'eth_blockNumber');
        $this->get('http://internal.test/login')->assertRedirect($root . '/dashboard');
    }

    public function test_login_restores_the_original_page_on_the_public_gateway(): void
    {
        $root = 'https://gateway.test/operations';
        URL::forceRootUrl($root);
        URL::forceScheme('https');
        $this->withHeaders([
            'X-Forwarded-Host' => 'gateway.test',
            'X-Forwarded-Port' => '80',
            'X-Forwarded-Proto' => 'http',
            'X-Forwarded-Prefix' => '/operations',
        ]);
        $path = '/dashboard/users?s=Test%20User';
        $user = $this->administrator();
        $this->get('http://internal.test' . $path)->assertRedirect($root . '/login');
        $this->post('http://internal.test/login', [
            'email' => $user->email, 'password' => 'test-password',
        ])->assertRedirect($root . $path);
    }

    public function test_guest_json_request_does_not_replace_the_browser_destination(): void
    {
        $this->get('/dashboard/settings')->assertRedirect(route('login'));
        $this->getJson('/dashboard/workers/api-data')
            ->assertUnauthorized()->assertSessionHas('url.intended', route('settings.index'));
    }

    public function test_expired_login_form_returns_a_safe_link_without_resubmitting(): void
    {
        // Laravel bypasses CSRF verification in the testing environment.
        $this->app['env'] = 'local';
        $this->post('/login', ['_token' => 'expired'])
            ->assertStatus(419)->assertSee(route('login'))->assertSeeText('Return to sign-in');
        $this->assertGuest();
    }

    public function test_rpc_error_does_not_prevent_access_or_show_a_false_height(): void
    {
        Http::fake(['*' => Http::response(['error' => ['code' => -32603]])]);
        $this->actingAs($this->administrator())->get('/dashboard')
            ->assertOk()->assertViewHas('blockNumber', 'Unavailable');
    }

    public function test_documentation_and_sign_in_are_available_behind_the_gateway(): void
    {
        URL::forceRootUrl('http://gateway.test/admin');
        Http::fake();
        $this->get('http://internal.test/documentation')->assertOk()->assertSeeText('dARK Documentation')
            ->assertSee('http://gateway.test/admin/frontEnd/images/ark-type.png', false);
        $this->assertFileExists(public_path('frontEnd/images/ark-type.png'));
        $this->get('http://internal.test/login')->assertOk()->assertSee('http://gateway.test/admin/assets/js/dashboard.js', false)
            ->assertDontSee('bootstrap-datepicker')->assertDontSee('bootstrap-wysihtml5')
            ->assertDontSee('jquery-mask')->assertDontSee('icheck-material');
        Http::assertNothingSent();
    }

    public function test_sidebar_preference_can_be_toggled_and_restored(): void
    {
        $user = $this->administrator();
        $this->actingAs($user)->get('/dashboard/settings')->assertOk()
            ->assertSee('data-menu-url="' . route('settings.changeMenu') . '"', false);
        $this->post('/dashboard/settings/change-menu')->assertOk();
        $this->assertTrue((bool) $user->settings(\App\Enums\SettingType::CollapseSidebar));
        $this->post('/dashboard/settings/change-menu')->assertOk();
        $this->assertFalse((bool) $user->settings(\App\Enums\SettingType::CollapseSidebar));
    }

    public function test_profile_and_user_pages_have_english_labels(): void
    {
        $user = $this->administrator();
        $this->actingAs($user);
        $this->get('/dashboard/settings')->assertOk()
            ->assertSeeText('Last sign-in')->assertSeeText('Never')
            ->assertSeeText('Profile information')->assertDontSee('data-delete-url', false)
            ->assertDontSee('pt-BR');
        $this->get('/dashboard/user/edit/' . $user->id)->assertOk()
            ->assertSeeText('Confirm password')->assertSeeText('Basic information');
        $this->get('/dashboard/users?s=absent')->assertOk()->assertSeeText('No users found.');
    }
}
