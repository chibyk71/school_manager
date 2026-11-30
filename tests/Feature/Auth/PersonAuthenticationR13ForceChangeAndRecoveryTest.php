<?php

namespace Tests\Feature\Auth;

use App\Enums\Auth\AccountLifecycle;
use App\Models\Auth\PasswordRecoveryRequest;
use App\Models\Profile;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Services\Auth\OfflinePasswordRecoveryService;
use App\Services\UserManagement\UserAccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Ninja\DeviceTracker\Modules\Location\Contracts\LocationProvider;
use Ninja\DeviceTracker\Modules\Location\DTO\Location;
use Tests\TestCase;

/**
 * R13 blockers: force-change MFA ordering, safe-device isolation, admin force-flag-only,
 * offline recovery, and session revocation hooks.
 */
class PersonAuthenticationR13ForceChangeAndRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private UserAccountService $accounts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->accounts = app(UserAccountService::class);

        config([
            'devices.user_agent_whitelist' => array_values(array_unique(array_merge(
                (array) config('devices.user_agent_whitelist', []),
                ['Symfony']
            ))),
            'devices.google_2fa_enabled' => false,
            'two-factor.safe_devices.enabled' => true,
        ]);

        if (interface_exists(LocationProvider::class)) {
            $this->app->instance(LocationProvider::class, new class implements LocationProvider
            {
                public function country(): ?string { return null; }
                public function region(): ?string { return null; }
                public function city(): ?string { return null; }
                public function postal(): ?string { return null; }
                public function latitude(): ?string { return null; }
                public function longitude(): ?string { return null; }
                public function timezone(): ?string { return null; }
                public function locate(string $ip): Location
                {
                    return Location::fromArray(['ip' => $ip]);
                }
            });
        }
    }

    private function makeActiveUser(string $username, string $password = 'password123', ?string $email = null): User
    {
        $person = Profile::factory()->create(array_filter(['email' => $email]));

        return $this->accounts->createForPerson($person, [
            'username' => $username,
            'password' => $password,
        ], [
            'lifecycle' => AccountLifecycle::Active,
            'send_notification' => false,
            'force_password_change' => false,
        ]);
    }

    private function enableMfa(User $user): User
    {
        $user->createTwoFactorAuth();
        $code = $user->makeTwoFactorCode();
        $this->assertTrue($user->confirmTwoFactorAuth($code));
        $this->travel(31)->seconds();

        return $user->fresh();
    }

    public function test_login_with_mfa_and_force_redirects_to_mfa_not_force_change(): void
    {
        $password = 'password123';
        $user = $this->makeActiveUser('force_mfa_order', $password);
        $user = $this->enableMfa($user);
        $this->accounts->setForcePasswordChange($user, true);

        $response = $this->post('/login', [
            'login' => 'force_mfa_order',
            'password' => $password,
        ]);

        $response->assertRedirect(route('2fa.challenge'));
        $this->assertAuthenticatedAs($user);
        $this->assertNull(session('auth.force_change_mfa_proof_at'));
    }

    public function test_force_change_update_rejected_without_mfa_proof_even_with_generic_2fa_marker(): void
    {
        $password = 'password123';
        $user = $this->makeActiveUser('force_no_proof', $password);
        $user = $this->enableMfa($user);
        $this->accounts->setForcePasswordChange($user, true);

        $this->actingAs($user);
        // Simulate safe-device / generic confirmation without purpose-bound proof.
        session(['auth.2fa_confirmed_at' => time()]);

        $response = $this->put('/password/force', [
            'password' => 'new-password-99',
            'password_confirmation' => 'new-password-99',
        ]);

        $response->assertSessionHasErrors();
        $user->refresh();
        $this->assertTrue($user->requiresPasswordChange());
        $this->assertTrue(Hash::check($password, $user->password));
    }

    public function test_successful_mfa_challenge_sets_force_proof_and_allows_replacement(): void
    {
        $password = 'password123';
        $user = $this->makeActiveUser('force_ok', $password);
        $user = $this->enableMfa($user);
        $this->accounts->setForcePasswordChange($user, true);

        $this->post('/login', ['login' => 'force_ok', 'password' => $password]);
        $totp = $user->fresh()->makeTwoFactorCode();
        $this->post('/2fa/verify', ['code' => $totp])->assertRedirect(route('password.force.edit'));
        $this->assertNotNull(session('auth.force_change_mfa_proof_at'));

        $this->put('/password/force', [
            'password' => 'brand-new-pass-1',
            'password_confirmation' => 'brand-new-pass-1',
        ])->assertRedirect();

        $user->refresh();
        $this->assertFalse($user->requiresPasswordChange());
        $this->assertTrue(Hash::check('brand-new-pass-1', $user->password));
        $this->assertNull(session('auth.force_change_mfa_proof_at'));
    }

    public function test_admin_require_password_change_does_not_alter_password_hash(): void
    {
        $user = $this->makeActiveUser('admin_force_only', 'keep-this-password');
        $before = $user->password;

        $result = $this->accounts->resetPassword($user, 'should-be-ignored', false);

        $this->assertTrue($result->requiresPasswordChange());
        $this->assertSame($before, $result->fresh()->password);
        $this->assertTrue(Hash::check('keep-this-password', $result->password));
    }

    public function test_offline_recovery_initiate_is_non_enumerating(): void
    {
        $school = School::factory()->create();
        $user = $this->makeActiveUser('recover_me', email: 'recover@example.com');
        $user->schools()->attach($school->id);

        $a = $this->from('/login')->post('/password/offline-recovery', [
            'login' => 'recover_me',
            'school_id' => $school->id,
        ]);
        $b = $this->from('/login')->post('/password/offline-recovery', [
            'login' => 'no_such_user_xyz',
            'school_id' => $school->id,
        ]);

        $a->assertSessionHasNoErrors();
        $b->assertSessionHasNoErrors();
        // Each public response must be non-enumerating (same generic status flash).
        $a->assertSessionHas('status', OfflinePasswordRecoveryService::GENERIC_INITIATE_MESSAGE);
        $b->assertSessionHas('status', OfflinePasswordRecoveryService::GENERIC_INITIATE_MESSAGE);
        $this->assertDatabaseHas('password_recovery_requests', [
            'user_id' => $user->id,
            'school_id' => $school->id,
            'status' => 'pending',
        ]);
    }

    public function test_offline_recovery_approval_redeems_and_preserves_mfa(): void
    {
        $school = School::factory()->create();
        $holder = $this->makeActiveUser('holder_rec', 'old-password-1', 'holder@example.com');
        $holder->schools()->attach($school->id);
        $holder = $this->enableMfa($holder);

        $admin = $this->makeActiveUser('admin_rec', email: 'admin-rec@example.com');
        $admin->schools()->attach($school->id);
        $this->grantAdminRole($admin, $school);

        $svc = app(OfflinePasswordRecoveryService::class);
        $svc->initiate($holder, $school);
        $req = PasswordRecoveryRequest::query()->where('user_id', $holder->id)->firstOrFail();

        $this->actingAs($admin);
        $approve = $this->postJson(route('password.offline.approve', $req));
        $approve->assertOk();
        $capability = $approve->json('capability');
        $this->assertNotEmpty($capability);

        $this->post('/logout');

        $this->post('/password/offline-recovery/redeem', [
            'capability' => $capability,
            'password' => 'recovered-pass-99',
            'password_confirmation' => 'recovered-pass-99',
        ])->assertRedirect(route('login'));

        $holder->refresh();
        $this->assertTrue(Hash::check('recovered-pass-99', $holder->password));
        $this->assertTrue($holder->hasTwoFactorEnabled());
        $this->assertDatabaseHas('password_recovery_requests', [
            'id' => $req->id,
            'status' => 'redeemed',
        ]);
        // Replay rejected
        $this->post('/password/offline-recovery/redeem', [
            'capability' => $capability,
            'password' => 'another-pass-99',
            'password_confirmation' => 'another-pass-99',
        ])->assertSessionHasErrors();
    }

    public function test_offline_recovery_prevents_self_approval(): void
    {
        $school = School::factory()->create();
        $user = $this->makeActiveUser('self_rec', email: 'self@example.com');
        $user->schools()->attach($school->id);
        $this->grantAdminRole($user, $school);

        app(OfflinePasswordRecoveryService::class)->initiate($user, $school);
        $req = PasswordRecoveryRequest::query()->where('user_id', $user->id)->firstOrFail();

        $this->actingAs($user);
        $this->postJson(route('password.offline.approve', $req))->assertStatus(422);
    }

    public function test_guest_cannot_access_2fa_challenge(): void
    {
        $this->get(route('2fa.challenge'))->assertRedirect(route('login'));
        $this->post(route('2fa.verify'), ['code' => '000000'])->assertRedirect(route('login'));
    }

    private function grantAdminRole(User $user, School $school): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('role_user')) {
            return;
        }
        $role = Role::query()->firstOrCreate(
            ['name' => 'admin', 'school_id' => null],
            ['display_name' => 'Admin']
        );
        DB::table('role_user')->insertOrIgnore([
            'role_id' => $role->id,
            'user_id' => $user->id,
            'user_type' => User::class,
            'school_id' => $school->id,
        ]);
    }
}
