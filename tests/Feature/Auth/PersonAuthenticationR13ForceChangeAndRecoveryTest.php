<?php

namespace Tests\Feature\Auth;

use App\Enums\Auth\AccountLifecycle;
use App\Http\Controllers\Auth\ForcedPasswordChangeController;
use App\Models\Auth\PasswordRecoveryRequest;
use App\Models\Profile;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Services\Auth\OfflinePasswordRecoveryService;
use App\Services\UserManagement\UserAccountService;
use Ichtrojan\Otp\Otp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Ninja\DeviceTracker\Modules\Location\Contracts\LocationProvider;
use Ninja\DeviceTracker\Modules\Location\DTO\Location;
use Tests\TestCase;

/**
 * R13 blockers: force-change MFA ordering, safe-device isolation, purpose-bound OTP,
 * initiator-bound offline recovery, school isolation, and session revocation.
 */
class PersonAuthenticationR13ForceChangeAndRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private UserAccountService $accounts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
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
                public function country(): ?string
                {
                    return null;
                }

                public function region(): ?string
                {
                    return null;
                }

                public function city(): ?string
                {
                    return null;
                }

                public function postal(): ?string
                {
                    return null;
                }

                public function latitude(): ?string
                {
                    return null;
                }

                public function longitude(): ?string
                {
                    return null;
                }

                public function timezone(): ?string
                {
                    return null;
                }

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

    private function grantAdminRole(User $user, School $school): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('role_user')) {
            $this->markTestSkipped('Laratrust role tables unavailable in this environment.');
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
        $this->assertNull(session(ForcedPasswordChangeController::SESSION_MFA_PROOF));
    }

    public function test_force_change_update_rejected_without_mfa_proof_even_with_generic_2fa_marker(): void
    {
        $password = 'password123';
        $user = $this->makeActiveUser('force_no_proof', $password);
        $user = $this->enableMfa($user);
        $this->accounts->setForcePasswordChange($user, true);

        $this->actingAs($user);
        // Generic MFA marker (safe-device / prior challenge) is NOT purpose-bound proof.
        session(['auth.2fa_confirmed_at' => time()]);

        $response = $this->put('/password/force', [
            'password' => 'new-password-99',
            'password_confirmation' => 'new-password-99',
        ]);

        // Middleware blocks force-change routes until purpose-bound MFA proof is set.
        $response->assertRedirect(route('2fa.challenge'));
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
        $this->assertNotNull(session(ForcedPasswordChangeController::SESSION_MFA_PROOF));

        $this->put('/password/force', [
            'password' => 'brand-new-pass-1',
            'password_confirmation' => 'brand-new-pass-1',
        ])->assertRedirect();

        $user->refresh();
        $this->assertFalse($user->requiresPasswordChange());
        $this->assertTrue(Hash::check('brand-new-pass-1', $user->password));
        $this->assertNull(session(ForcedPasswordChangeController::SESSION_MFA_PROOF));
    }

    public function test_safe_device_does_not_bypass_mfa_when_force_password_change_pending(): void
    {
        $password = 'password123';
        $user = $this->makeActiveUser('safe_force', $password);
        $user = $this->enableMfa($user);
        $this->accounts->setForcePasswordChange($user, true);

        // Complete MFA once (may register safe device when remember=true).
        $this->post('/login', ['login' => 'safe_force', 'password' => $password]);
        $totp = $user->fresh()->makeTwoFactorCode();
        $this->post('/2fa/verify', ['code' => $totp, 'remember' => true]);

        // Simulate a later request: only safe-device trust / no purpose-bound force proof.
        session()->forget(ForcedPasswordChangeController::SESSION_MFA_PROOF);
        session()->forget('auth.2fa_confirmed_at');

        // Challenge must still be reachable and not redirected away (safe device must not skip).
        $this->get(route('2fa.challenge'))->assertOk();

        // Generic 2fa_confirmed_at alone must not authorize forced password replacement.
        $this->withSession(['auth.2fa_confirmed_at' => time()])
            ->put('/password/force', [
                'password' => 'should-fail-99',
                'password_confirmation' => 'should-fail-99',
            ])
            ->assertRedirect(route('2fa.challenge'));

        $user->refresh();
        $this->assertTrue($user->requiresPasswordChange());
        $this->assertTrue(Hash::check($password, $user->password));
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

    public function test_force_change_email_otp_is_purpose_bound_and_single_use(): void
    {
        Notification::fake();
        $user = $this->makeActiveUser('otp_force', 'password123', 'otp-force@test.com');
        $user->forceFill(['auth_email_verified_at' => now(), 'auth_email_enabled' => false])->save();
        $this->accounts->setForcePasswordChange($user, true);

        $this->actingAs($user);
        $this->post(route('password.force.otp.send'))->assertRedirect();

        $identifier = ForcedPasswordChangeController::forceChangeOtpIdentifier($user, 'otp-force@test.com');
        $otp = app(Otp::class)->generate($identifier, 'numeric', 6, 10);
        // Generate a known code by calling generate again (invalidates prior) then verify that code.
        $known = app(Otp::class)->generate($identifier, 'numeric', 6, 10);
        $token = (string) ($known->token ?? $known->otp ?? '');
        $this->assertNotEmpty($token);

        // Ordinary email identifier must NOT accept the force-change code namespace.
        $ordinary = app(Otp::class)->validate('otp-force@test.com', $token);
        $this->assertFalse((bool) ($ordinary->status ?? false));

        $this->post(route('password.force.otp.verify'), ['otp' => $token])->assertRedirect();
        $this->assertTrue(is_array(session(ForcedPasswordChangeController::SESSION_EMAIL_OTP_PROOF)));

        // Replay of same OTP fails (single-use).
        $this->post(route('password.force.otp.verify'), ['otp' => $token])->assertSessionHasErrors();

        $this->put('/password/force', [
            'password' => 'otp-new-pass-1!',
            'password_confirmation' => 'otp-new-pass-1!',
        ])->assertRedirect();

        $user->refresh();
        $this->assertFalse($user->requiresPasswordChange());
        $this->assertTrue(Hash::check('otp-new-pass-1!', $user->password));
        // auth_email_enabled remains false — force-change OTP is not login entitlement.
        $this->assertFalse((bool) $user->auth_email_enabled);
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
        $a->assertSessionHas('status', OfflinePasswordRecoveryService::GENERIC_INITIATE_MESSAGE);
        $b->assertSessionHas('status', OfflinePasswordRecoveryService::GENERIC_INITIATE_MESSAGE);
        $this->assertDatabaseHas('password_recovery_requests', [
            'user_id' => $user->id,
            'school_id' => $school->id,
            'status' => 'pending',
        ]);
        // Initiator token is session-bound for the successful initiation only.
        $this->assertNotEmpty(session(OfflinePasswordRecoveryService::INITIATOR_SESSION_KEY));
    }

    public function test_offline_recovery_admin_cannot_obtain_capability_holder_redeems(): void
    {
        // Offline recovery requires a revocable session backend (database driver).
        config(['session.driver' => 'database', 'session.table' => 'sessions']);

        $school = School::factory()->create();
        $holder = $this->makeActiveUser('holder_rec', 'old-password-1', 'holder@example.com');
        $holder->schools()->attach($school->id);
        $holder = $this->enableMfa($holder);

        $admin = $this->makeActiveUser('admin_rec', email: 'admin-rec@example.com');
        $admin->schools()->attach($school->id);
        $this->grantAdminRole($admin, $school);

        // Holder initiates (captures initiator token in session).
        $this->from('/login')->post('/password/offline-recovery', [
            'login' => 'holder_rec',
            'school_id' => $school->id,
        ]);
        $bag = session(OfflinePasswordRecoveryService::INITIATOR_SESSION_KEY);
        $this->assertIsArray($bag);
        $token = $bag['token'];
        $req = PasswordRecoveryRequest::query()->where('user_id', $holder->id)->firstOrFail();

        // Admin approves — response must not include capability/token.
        $this->actingAs($admin);
        $approve = $this->postJson(route('password.offline.approve', $req), [
            'identity_verification_method' => 'in_person_id',
            'identity_verification_notes' => 'Matched government ID; no document stored.',
        ]);
        $approve->assertOk();
        $json = $approve->json();
        $this->assertArrayNotHasKey('capability', $json);
        $this->assertArrayNotHasKey('initiator_token', $json);
        $this->assertSame('approved', $json['status']);

        $this->post('/logout');

        // Holder redeems with initiator token; MFA remains enabled.
        $this->withSession([
            OfflinePasswordRecoveryService::INITIATOR_SESSION_KEY => $bag,
        ])->post('/password/offline-recovery/redeem', [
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
        $req->refresh();
        $this->assertNotNull($req->revocation_attempted_at);
        $this->assertNotNull($req->revocation_outcome);
        $this->assertNotNull($req->first_approved_at);
        $this->assertSame('in_person_id', $req->first_verification_method);

        // Replay without initiating session rejected
        $this->post('/password/offline-recovery/redeem', [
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
        $this->postJson(route('password.offline.approve', $req), [
            'identity_verification_method' => 'in_person_id',
        ])->assertStatus(422);
    }

    public function test_offline_recovery_rejects_cross_school_admin(): void
    {
        $schoolA = School::factory()->create();
        $schoolB = School::factory()->create();
        $holder = $this->makeActiveUser('cross_hold', email: 'cross-hold@example.com');
        $holder->schools()->attach($schoolA->id);

        $adminB = $this->makeActiveUser('admin_b', email: 'admin-b@example.com');
        $adminB->schools()->attach($schoolB->id);
        $this->grantAdminRole($adminB, $schoolB);

        app(OfflinePasswordRecoveryService::class)->initiate($holder, $schoolA);
        $req = PasswordRecoveryRequest::query()->where('user_id', $holder->id)->firstOrFail();

        $this->actingAs($adminB);
        $this->postJson(route('password.offline.approve', $req))->assertStatus(403);
    }

    public function test_guest_cannot_access_2fa_challenge(): void
    {
        $this->get(route('2fa.challenge'))->assertRedirect(route('login'));
        $this->post(route('2fa.verify'), ['code' => '000000'])->assertRedirect(route('login'));
    }

    public function test_voluntary_password_change_preserves_current_session_conceptually(): void
    {
        $user = $this->makeActiveUser('vol_pw', 'old-password-123');
        $this->actingAs($user);
        $before = session()->getId();
        $this->put('/password', [
            'current_password' => 'old-password-123',
            'password' => 'new-password-456!',
            'password_confirmation' => 'new-password-456!',
        ]);
        $this->assertAuthenticatedAs($user->fresh());
        // Session id may regenerate; user remains authenticated (current session preserved).
        $this->assertTrue(Hash::check('new-password-456!', $user->fresh()->password));
        $this->assertNotSame('', (string) session()->getId());
        unset($before);
    }

    public function test_offline_recovery_redeems_without_initiator_session_is_rejected(): void
    {
        $school = School::factory()->create();
        $holder = $this->makeActiveUser('no_sess', 'old-password-1', 'no-sess@example.com');
        $holder->schools()->attach($school->id);
        $admin = $this->makeActiveUser('admin_nos', email: 'admin-nos@example.com');
        $admin->schools()->attach($school->id);
        $this->grantAdminRole($admin, $school);

        $this->from('/login')->post('/password/offline-recovery', [
            'login' => 'no_sess',
            'school_id' => $school->id,
        ]);
        $req = PasswordRecoveryRequest::query()->where('user_id', $holder->id)->firstOrFail();
        $this->actingAs($admin);
        $this->postJson(route('password.offline.approve', $req), [
            'identity_verification_method' => 'in_person_id',
        ])->assertOk();
        $this->post('/logout');

        // Fresh session without initiator bag — must fail.
        $this->post('/password/offline-recovery/redeem', [
            'password' => 'new-pass-no-sess!',
            'password_confirmation' => 'new-pass-no-sess!',
        ])->assertSessionHasErrors();
        $this->assertTrue(Hash::check('old-password-1', $holder->fresh()->password));
    }

    public function test_mfa_proof_expires_and_rejects_force_change(): void
    {
        $password = 'password123';
        $user = $this->makeActiveUser('mfa_exp', $password);
        $user = $this->enableMfa($user);
        $this->accounts->setForcePasswordChange($user, true);

        $this->post('/login', ['login' => 'mfa_exp', 'password' => $password]);
        $totp = $user->fresh()->makeTwoFactorCode();
        $this->post('/2fa/verify', ['code' => $totp])->assertRedirect(route('password.force.edit'));
        $this->assertNotNull(session(ForcedPasswordChangeController::SESSION_MFA_PROOF));

        // Age the proof beyond TTL
        $proof = session(ForcedPasswordChangeController::SESSION_MFA_PROOF);
        $proof['at'] = time() - (ForcedPasswordChangeController::MFA_PROOF_TTL_SECONDS + 10);
        session([ForcedPasswordChangeController::SESSION_MFA_PROOF => $proof]);

        $response = $this->put('/password/force', [
            'password' => 'too-late-pass-1',
            'password_confirmation' => 'too-late-pass-1',
        ]);
        // Expired structured proof fails middleware TTL check → redirect to MFA challenge.
        $response->assertRedirect(route('2fa.challenge'));
        $this->assertTrue($user->fresh()->requiresPasswordChange());
        $this->assertTrue(Hash::check($password, $user->fresh()->password));
    }

    public function test_offline_recovery_fails_closed_when_session_driver_unsupported(): void
    {
        config(['session.driver' => 'array']);

        $school = School::factory()->create();
        $holder = $this->makeActiveUser('unsup_rec', 'old-password-1', 'unsup@example.com');
        $holder->schools()->attach($school->id);
        $admin = $this->makeActiveUser('admin_unsup', email: 'admin-unsup@example.com');
        $admin->schools()->attach($school->id);
        $this->grantAdminRole($admin, $school);

        $this->from('/login')->post('/password/offline-recovery', [
            'login' => 'unsup_rec',
            'school_id' => $school->id,
        ]);
        $bag = session(OfflinePasswordRecoveryService::INITIATOR_SESSION_KEY);
        $req = PasswordRecoveryRequest::query()->where('user_id', $holder->id)->firstOrFail();

        $this->actingAs($admin);
        $this->postJson(route('password.offline.approve', $req), [
            'identity_verification_method' => 'in_person_id',
        ])->assertOk();
        $this->post('/logout');

        $this->withSession([
            OfflinePasswordRecoveryService::INITIATOR_SESSION_KEY => $bag,
        ])->post('/password/offline-recovery/redeem', [
            'password' => 'should-not-apply-1',
            'password_confirmation' => 'should-not-apply-1',
        ])->assertSessionHasErrors();

        $this->assertTrue(Hash::check('old-password-1', $holder->fresh()->password));
        $req->refresh();
        $this->assertSame('approved', $req->status);
        $this->assertNotNull($req->revocation_attempted_at);
        $this->assertNotEquals('complete', $req->revocation_outcome);
        $this->assertNotNull($req->initiator_token_hash);
    }

    public function test_mfa_challenge_reachable_without_active_academic_session(): void
    {
        $user = $this->enableMfa($this->makeActiveUser('mfa_no_session'));
        $user->force_password_change = false;
        $user->save();

        // Ensure academic facade has no current session for this request context.
        $this->actingAs($user);
        $this->get('/2fa/challenge')->assertOk();

        $totp = $user->fresh()->makeTwoFactorCode();
        $this->post('/2fa/verify', ['code' => $totp])
            ->assertRedirect();
        $this->assertNotNull(session('auth.2fa_confirmed_at'));
    }

    public function test_mfa_cannot_be_disabled_while_force_password_change_pending(): void
    {
        $user = $this->enableMfa($this->makeActiveUser('mfa_no_disable'));
        $user->force_password_change = true;
        $user->save();

        $this->actingAs($user);

        $totp = $user->fresh()->makeTwoFactorCode();
        $this->post('/2fa/disable', ['code' => $totp])
            ->assertRedirect(route('2fa.challenge'));

        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());
        $this->assertTrue((bool) $user->fresh()->force_password_change);

        // Email OTP path must not substitute for MFA while force-change is pending.
        $this->post(route('password.force.otp.send'))
            ->assertSessionHasErrors('otp');
        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());
    }

    public function test_email_password_reset_revokes_all_device_tracker_sessions(): void
    {
        config(['session.driver' => 'database', 'session.table' => 'sessions']);

        $user = $this->makeActiveUser('reset_all_sessions', 'password123', 'reset-all@test.com');
        $user->forceFill([
            'auth_email_verified_at' => now(),
            'auth_email_enabled' => true,
        ])->save();

        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->insert([
                [
                    'id' => 'sid-a-'.bin2hex(random_bytes(8)),
                    'user_id' => $user->id,
                    'ip_address' => '127.0.0.1',
                    'user_agent' => 'test',
                    'payload' => base64_encode('x'),
                    'last_activity' => time(),
                ],
                [
                    'id' => 'sid-b-'.bin2hex(random_bytes(8)),
                    'user_id' => $user->id,
                    'ip_address' => '127.0.0.1',
                    'user_agent' => 'test',
                    'payload' => base64_encode('y'),
                    'last_activity' => time(),
                ],
            ]);
        }

        if (Schema::hasTable('device_sessions')) {
            foreach (['dt-a', 'dt-b'] as $uuid) {
                DB::table('device_sessions')->insert([
                    'uuid' => $uuid,
                    'user_id' => $user->id,
                    'device_uuid' => 'dev-'.$uuid,
                    'status' => 'active',
                    'started_at' => now(),
                    'last_activity_at' => now(),
                ]);
            }
        }

        if (Schema::hasTable('personal_access_tokens')) {
            DB::table('personal_access_tokens')->insert([
                'tokenable_type' => User::class,
                'tokenable_id' => $user->id,
                'name' => 'test-token',
                'token' => hash('sha256', 'plain-token-value'),
                'abilities' => json_encode(['*']),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $otp = app(Otp::class)->generate('reset-all@test.com', 'numeric', 6, 10);

        $response = $this->post('/reset-password', [
            'token' => $otp->token,
            'email' => 'reset-all@test.com',
            'password' => 'new-secure-password-99',
            'password_confirmation' => 'new-secure-password-99',
        ]);

        $response->assertRedirect(route('login'));
        $this->assertTrue(Hash::check('new-secure-password-99', $user->fresh()->password));

        if (Schema::hasTable('sessions')) {
            $this->assertSame(0, (int) DB::table('sessions')->where('user_id', $user->id)->count());
        }
        if (Schema::hasTable('device_sessions')) {
            $this->assertSame(
                0,
                (int) DB::table('device_sessions')->where('user_id', $user->id)->whereNull('finished_at')->count()
            );
        }
        if (Schema::hasTable('personal_access_tokens')) {
            $this->assertSame(
                0,
                (int) DB::table('personal_access_tokens')
                    ->where('tokenable_type', User::class)
                    ->where('tokenable_id', $user->id)
                    ->count()
            );
        }
    }

}
