<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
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

    public function test_disabled_email_verification_and_scaffold_pages_have_no_routes(): void
    {
        Notification::fake();
        $this->actingAs($this->administrator());
        foreach (['verification.notice', 'verification.verify', 'verification.resend'] as $name) {
            $this->assertFalse(Route::has($name));
        }
        $this->get('/email/verify')->assertNotFound();
        $this->get('/email/verify/1/unused')->assertNotFound();
        $this->post('/email/resend')->assertNotFound();
        $this->get('/home')->assertNotFound();
        Notification::assertNothingSent();
    }

    public function test_password_confirmation_still_requires_the_current_password(): void
    {
        $this->get('/password/confirm')->assertRedirect(route('login'));
        $this->actingAs($this->administrator())->get('/password/confirm')
            ->assertOk()->assertSeeText('Enter your password to continue');
        $this->postJson('/password/confirm', ['password' => 'wrong'])->assertJsonValidationErrors('password');
        $this->postJson('/password/confirm', ['password' => 'test-password'])
            ->assertNoContent()->assertSessionHas('auth.password_confirmed_at');
    }

    public function publicRoots(): array
    {
        return [['https://gateway.test/admin'], ['https://dashboard.test']];
    }

    /** @dataProvider publicRoots */
    public function test_reset_link_works_once_through_the_public_gateway(string $root): void
    {
        Notification::fake();
        URL::forceRootUrl($root);
        URL::forceScheme('https');
        if ($prefix = parse_url($root, PHP_URL_PATH)) {
            $this->withHeaders([
                'X-Forwarded-Host' => parse_url($root, PHP_URL_HOST),
                'X-Forwarded-Proto' => 'https',
                'X-Forwarded-Prefix' => $prefix,
            ]);
        }
        $user = $this->administrator();
        $user->update(['email' => 'test+dashboard@example.org']);
        $this->get('http://internal.test/password/reset')->assertOk()
            ->assertSee('action="' . $root . '/password/email"', false);
        $this->post('http://internal.test/password/email', ['email' => $user->email])
            ->assertSessionHasNoErrors()->assertSessionHas('status');
        Notification::assertSentTo($user, ResetPassword::class);
        $notification = Notification::sent($user, ResetPassword::class)->sole();
        $link = $notification->toMail($user)->actionUrl;
        $this->assertStringStartsWith($root . '/password/reset/', $link);

        // Only submit the fields that the browser actually receives after the gateway strips /admin.
        $page = $this->get('http://internal.test' . substr($link, strlen($root)))->assertOk()
            ->assertSee('action="' . $root . '/password/reset"', false);
        $document = new \DOMDocument();
        $document->loadHTML($page->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $fields = [];
        foreach ($document->getElementsByTagName('input') as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        $this->assertSame($user->email, $fields['email'] ?? null);
        $this->assertSame($notification->token, $fields['token'] ?? null);
        $this->assertArrayHasKey('password', $fields);
        $this->assertArrayHasKey('password_confirmation', $fields);
        $fields['password'] = $fields['password_confirmation'] = 'updated-test-password';
        $this->post('http://internal.test/password/reset', ['email' => 'different@example.org'] + $fields)
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertTrue(Hash::check('test-password', $user->fresh()->password));

        $this->post('http://internal.test/password/reset', $fields)
            ->assertSessionHasNoErrors()->assertRedirect($root . '/dashboard');
        $this->assertAuthenticatedAs($user);
        $this->post('http://internal.test/logout')->assertRedirect();
        $this->assertGuest();
        $fields['password'] = $fields['password_confirmation'] = 'another-test-password';
        $this->post('http://internal.test/password/reset', $fields)->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertTrue(Hash::check('updated-test-password', $user->fresh()->password));
        $this->post('http://internal.test/login', ['email' => $user->email, 'password' => 'updated-test-password'])
            ->assertRedirect($root . '/dashboard');
        $this->assertAuthenticatedAs($user);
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

    public function test_pages_have_local_assets_without_a_frontend_build(): void
    {
        $base = 'http://gateway.test/admin';
        URL::forceRootUrl($base);
        foreach (['/login', '/documentation', '/password/reset', '/dashboard/settings'] as $path) {
            if ($path === '/dashboard/settings') {
                $this->actingAs($this->administrator());
            }
            $page = $this->get('http://internal.test' . $path)->assertOk();
            $page->assertDontSee('css/app.css')->assertDontSee('js/app.js');
            $html = new \DOMDocument();
            $html->loadHTML($page->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $assets = (new \DOMXPath($html))->query('//script/@src | //link/@href | //img/@src');
            $this->assertGreaterThan(0, $assets->length);
            foreach ($assets as $asset) {
                $url = $asset->value;
                if (parse_url($url, PHP_URL_HOST) === 'fonts.googleapis.com') {
                    continue;
                }
                $this->assertStringStartsWith($base . '/', $url);
                $file = public_path(substr(parse_url($url, PHP_URL_PATH), strlen('/admin/')));
                $this->assertFileExists($file);
                $this->assertGreaterThan(0, filesize($file), $file);
            }
        }
    }

    public function test_documentation_and_sign_in_are_available_behind_the_gateway(): void
    {
        URL::forceRootUrl('http://gateway.test/admin');
        Http::fake();
        $guide = $this->get('http://internal.test/documentation')->assertOk()
            ->assertSeeText('dARK Documentation')
            ->assertSee('http://gateway.test/admin/login', false)
            ->assertSeeText('?metadata=original')
            ->assertSeeText('?metadata=oai_dc&view=source')
            ->assertSeeText('Published ARKs')
            ->assertSeeText('Check workers')
            ->assertSee('http://gateway.test/admin/frontEnd/images/ark-type.png', false);
        $html = new \DOMDocument();
        $html->loadHTML($guide->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($html);
        $links = $xpath->query('//nav/a/@href');
        $this->assertGreaterThan(0, $links->length);
        foreach ($links as $link) {
            $this->assertStringStartsWith('#', $link->value);
            $id = substr($link->value, 1);
            $this->assertSame(1, $xpath->query("//*[@id='$id']")->length, $id);
        }
        $this->assertFileExists(public_path('frontEnd/images/ark-type.png'));
        $this->get('http://internal.test/login')->assertOk()->assertSee('http://gateway.test/admin/assets/js/dashboard.js', false)
            ->assertDontSee('bootstrap-datepicker')->assertDontSee('bootstrap-wysihtml5')
            ->assertDontSee('jquery-mask')->assertDontSee('icheck-material')->assertDontSee('icheck-bootstrap');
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
