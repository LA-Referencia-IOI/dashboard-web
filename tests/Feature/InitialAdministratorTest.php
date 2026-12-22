<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class InitialAdministratorTest extends TestCase
{
    private $file;
    private $input;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = tempnam(sys_get_temp_dir(), 'dashboard-');
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $this->file]);
        $this->artisan('migrate', ['--seed' => true])->assertExitCode(0);
        $this->input = [
            'dataset_id' => (string) Str::uuid(),
            'email' => 'owner@example.org',
            'name' => 'Owner',
            'password' => Str::random(43),
        ];
    }

    protected function tearDown(): void
    {
        DB::disconnect();
        unlink($this->file);
        parent::tearDown();
    }

    private function bootstrap(array $data): string
    {
        $command = new Process([PHP_BINARY, 'artisan', 'dashboard:bootstrap-admin', '--no-interaction'],
            base_path(), ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->file, 'APP_ENV' => 'testing']);
        $command->setInput(json_encode($data));
        $command->mustRun();
        $this->assertStringNotContainsString($this->input['password'], $command->getErrorOutput().$command->getOutput());
        return trim($command->getOutput());
    }

    public function test_lost_reply_and_repeated_migrations_cannot_reset_or_recreate_an_account(): void
    {
        $this->assertDatabaseCount('users', 0);
        $this->assertSame('empty', $this->bootstrap(['dataset_id' => $this->input['dataset_id']]));
        $this->assertSame('created', $this->bootstrap($this->input));
        $user = User::sole();
        $this->assertTrue($user->must_change_password);
        $this->assertSame(0, $user->profile);
        $this->assertTrue(Hash::check($this->input['password'], $user->password));
        $this->assertSame('initialized', $this->bootstrap($this->input));
        $this->assertSame($user->password, $user->fresh()->password);

        $user->update(['email' => 'changed@example.org', 'password' => Hash::make('new password')]);
        $this->artisan('migrate', ['--seed' => true])->assertExitCode(0);
        $this->assertSame('initialized', $this->bootstrap($this->input));
        $this->assertSame($user->password, User::sole()->password);
        $this->assertSame('changed@example.org', User::sole()->email);
        $this->assertSame('conflict', $this->bootstrap(['dataset_id' => (string) Str::uuid()]));
        $user->delete();
        $this->assertSame('initialized', $this->bootstrap($this->input));
        $this->assertDatabaseCount('users', 0);
    }

    public function test_failed_user_insert_rolls_back_the_database_receipt(): void
    {
        DB::statement("CREATE TRIGGER reject_user BEFORE INSERT ON users BEGIN SELECT RAISE(ABORT, 'cut'); END");
        try {
            $this->bootstrap($this->input);
            $this->fail('The insert should have failed');
        } catch (\Symfony\Component\Process\Exception\ProcessFailedException $exception) {
            $this->assertStringNotContainsString($this->input['password'], $exception->getMessage());
        }
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('dashboard_bootstrap', 0);
        DB::statement('DROP TRIGGER reject_user');
        $this->assertSame('created', $this->bootstrap($this->input));
        $this->assertDatabaseCount('users', 1);
    }

    public function test_existing_database_is_never_adopted(): void
    {
        User::create(['name' => 'Existing', 'email' => 'admin@example.org', 'profile' => 0, 'password' => bcrypt('existing')]);
        $this->assertSame('conflict', $this->bootstrap($this->input));
        $this->assertFalse(User::sole()->must_change_password);
        $this->assertDatabaseCount('dashboard_bootstrap', 0);
    }

    public function test_another_session_with_the_temporary_password_loses_access_after_rotation(): void
    {
        $this->assertSame('created', $this->bootstrap($this->input));
        $this->post('/login', ['email' => $this->input['email'], 'password' => $this->input['password']])
            ->assertRedirect(route('initial-password.edit'));
        User::query()->update(['password' => bcrypt('new credential'), 'must_change_password' => false]);
        $this->app['auth']->forgetGuards();
        $this->get('/dashboard/users')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_temporary_password_cannot_access_dashboard_until_replaced(): void
    {
        URL::forceRootUrl('https://gateway.test/admin');
        URL::forceScheme('https');
        $this->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'gateway.test', 'X-Forwarded-Prefix' => '/admin']);
        $this->assertSame('created', $this->bootstrap($this->input));
        $login = ['email' => $this->input['email'], 'password' => $this->input['password']];
        $this->post('http://internal.test/login', $login)->assertRedirect(route('initial-password.edit'));
        $this->get('http://internal.test/initial-password')->assertOk()->assertSeeText('Change your temporary password')
            ->assertSee('https://gateway.test/admin/initial-password', false);
        $this->get('http://internal.test/dashboard/users')->assertRedirect(route('initial-password.edit'));
        $this->postJson('http://internal.test/dashboard/user/create', [])->assertForbidden();
        $this->getJson('http://internal.test/dashboard/arks/api/count')->assertForbidden();
        $this->assertDatabaseCount('users', 1);

        $temporary = $login['password'];
        $this->post('http://internal.test/initial-password', ['current_password' => $temporary, 'password' => $temporary,
            'password_confirmation' => $temporary])->assertSessionHasErrors('password');
        $new = ['password' => 'My new test password', 'password_confirmation' => 'My new test password'];
        $this->post('http://internal.test/initial-password', $new + ['current_password' => 'wrong'])->assertSessionHasErrors('current_password');
        $this->assertTrue(User::sole()->must_change_password);
        $this->post('http://internal.test/initial-password', $new + ['current_password' => $temporary])->assertRedirect(route('home.index'));
        $this->assertFalse(User::sole()->must_change_password);
        $this->get('http://internal.test/dashboard/user/create')->assertOk();
        $this->get('http://internal.test/initial-password')->assertForbidden();
        $this->post('http://internal.test/logout');
        $this->post('http://internal.test/login', $login)->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post('http://internal.test/login', ['email' => $login['email'], 'password' => $new['password']])->assertRedirect(route('home.index'));
    }
}
