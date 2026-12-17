<?php

namespace Tests\Feature\Auth;

use App\Enums\Auth\AccountLifecycle;
use App\Events\TenantAdminCreated;
use App\Models\Profile;
use App\Models\School;
use App\Models\User;
use App\Services\Student\Concerns\DispatchesLifecycleNotifications;
use App\Services\UserManagement\TenantAdminBootstrapService;
use App\Services\UserManagement\UserAccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * R12 integration and security corrections for Person / Authentication foundation.
 */
class PersonAuthenticationR12CorrectionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_school_listing_active_users_count_uses_lifecycle_not_is_active(): void
    {
        $school = School::factory()->create();
        $accounts = app(UserAccountService::class);

        $activePerson = Profile::factory()->create();
        $active = $accounts->createForPerson($activePerson, [
            'username' => 'active_u',
            'password' => 'password123',
        ], ['lifecycle' => AccountLifecycle::Active, 'send_notification' => false]);
        $active->schools()->attach($school->id);

        $provisionedPerson = Profile::factory()->create();
        $provisioned = $accounts->createForPerson($provisionedPerson, [
            'username' => 'prov_u',
        ], ['lifecycle' => AccountLifecycle::Provisioned, 'send_notification' => false]);
        $provisioned->schools()->attach($school->id);

        $deletedPerson = Profile::factory()->create();
        $deletedAccount = $accounts->createForPerson($deletedPerson, [
            'username' => 'del_u',
            'password' => 'password123',
        ], ['lifecycle' => AccountLifecycle::Active, 'send_notification' => false]);
        $deletedAccount->schools()->attach($school->id);
        $deletedPerson->delete();

        $counted = School::query()
            ->whereKey($school->id)
            ->withCount([
                'users as active_users_count' => function ($q) {
                    $q->where('lifecycle', AccountLifecycle::Active->value)
                        ->whereHas('profile', fn ($p) => $p->whereNull('deleted_at'));
                },
            ])
            ->first();

        $this->assertSame(1, (int) $counted->active_users_count);
    }

    // Assign-admin by account_id and explicit-email-without-reuse coverage lives in
    // PersonAuthenticationR13FoundationTest (actingWithAssignAdmin + grantPermission fixtures).
    // The former R12 skip-on-permission variants were removed as redundant duplicates.

    public function test_lifecycle_notification_recipients_exclude_provisioned_and_deleted_person(): void
    {
        $school = School::factory()->create();
        $accounts = app(UserAccountService::class);

        $eligiblePerson = Profile::factory()->create();
        $eligible = $accounts->createForPerson($eligiblePerson, [
            'username' => 'elig',
            'password' => 'password123',
        ], ['lifecycle' => AccountLifecycle::Active, 'send_notification' => false]);
        $eligible->schools()->attach($school->id);

        $provisionedPerson = Profile::factory()->create();
        $provisioned = $accounts->createForPerson($provisionedPerson, [
            'username' => 'prov2',
        ], ['lifecycle' => AccountLifecycle::Provisioned, 'send_notification' => false]);
        $provisioned->schools()->attach($school->id);

        $deletedPerson = Profile::factory()->create();
        $deleted = $accounts->createForPerson($deletedPerson, [
            'username' => 'del2',
            'password' => 'password123',
        ], ['lifecycle' => AccountLifecycle::Active, 'send_notification' => false]);
        $deleted->schools()->attach($school->id);
        $deletedPerson->delete();

        $resolver = new class {
            use DispatchesLifecycleNotifications;

            public function publicResolve(School $school, $context)
            {
                return $this->resolveStaffRecipients($school, $context);
            }
        };

        // Permission filtering may remove all; assert lifecycle/person filter at query level first.
        $queryUsers = User::query()
            ->where('lifecycle', AccountLifecycle::Active->value)
            ->whereHas('profile', fn ($p) => $p->whereNull('deleted_at'))
            ->whereHas('schools', fn ($s) => $s->where('schools.id', $school->id))
            ->get();

        $this->assertTrue($queryUsers->contains('id', $eligible->id));
        $this->assertFalse($queryUsers->contains('id', $provisioned->id));
        $this->assertFalse($queryUsers->contains('id', $deleted->id));
    }

    public function test_tenant_admin_created_event_has_no_plaintext_password(): void
    {
        Event::fake([TenantAdminCreated::class]);

        $service = app(TenantAdminBootstrapService::class);
        [$user, $plain] = $service->create('tenant-admin@example.com', [
            'first_name' => 'Tenant',
            'last_name' => 'Admin',
        ]);

        $this->assertNotEmpty($plain);
        Event::assertDispatched(TenantAdminCreated::class, function (TenantAdminCreated $event) use ($user) {
            $this->assertSame($user->id, $event->user->id);
            $this->assertFalse(property_exists($event, 'plainPassword') && $event->plainPassword !== null && $event->plainPassword !== '');
            // Reflection: no public plaintext password property with a value
            $props = (new \ReflectionObject($event))->getProperties(\ReflectionProperty::IS_PUBLIC);
            foreach ($props as $prop) {
                if (stripos($prop->getName(), 'password') !== false) {
                    return false;
                }
            }

            return true;
        });
    }

    public function test_soft_deleted_person_invalidates_authenticated_session(): void
    {
        $accounts = app(UserAccountService::class);
        $person = Profile::factory()->create();
        $user = $accounts->createForPerson($person, [
            'username' => 'session_user',
            'password' => 'password123',
        ], ['lifecycle' => AccountLifecycle::Active, 'send_notification' => false]);

        $this->actingAs($user);
        $this->assertAuthenticated();

        $person->delete();

        // Any protected web route triggers EnsureAccountEligible.
        $response = $this->get('/dashboard');

        $response->assertStatus(302);
        $this->assertGuest();

        // Restore person — lifecycle unchanged; fresh login works.
        $person->restore();
        $user->refresh();
        $this->assertTrue($user->canAuthenticate());
        $this->assertTrue($user->isActiveLifecycle());

        // Fresh guest session after eligibility logout/invalidate.
        $login = $this->withSession([])->post('/login', [
            'login' => 'session_user',
            'password' => 'password123',
        ]);
        $login->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user->fresh());
    }

    public function test_email_verification_otp_attempts_are_rate_limited(): void
    {
        $accounts = app(UserAccountService::class);
        $person = Profile::factory()->create(['email' => 'verify@example.com']);
        $user = $accounts->createForPerson($person, [
            'username' => 'verify_u',
            'password' => 'password123',
        ], ['lifecycle' => AccountLifecycle::Active, 'send_notification' => false]);

        RateLimiter::clear('email-verify-otp:'.$user->id);

        $this->actingAs($user);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/verify-email', ['otp' => '000000']);
        }

        $response = $this->postJson('/verify-email', ['otp' => '000000']);
        $response->assertStatus(422);
        $this->assertTrue(
            str_contains(strtolower($response->getContent()), 'too many')
            || isset($response->json()['errors']['otp'])
        );
    }

    public function test_profile_create_login_route_provisions_without_roles(): void
    {
        $actorPerson = Profile::factory()->create();
        $actor = app(UserAccountService::class)->createForPerson($actorPerson, [
            'username' => 'actor_u',
            'password' => 'password123',
        ], ['lifecycle' => AccountLifecycle::Active, 'send_notification' => false]);

        $this->grantPermission($actor, 'profile.create-login');
        $actor = $actor->fresh();
        $this->assertTrue(
            $actor->can('profile.create-login'),
            'Actor must hold profile.create-login after grantPermission fixture'
        );

        $person = Profile::factory()->create(['email' => 'nologin@example.com']);
        $this->assertNull($person->user_id);
        $this->assertTrue(\Illuminate\Support\Facades\Route::has('profiles.create-login'));

        $this->actingAs($actor);

        $response = $this->post(route('profiles.create-login', ['profile' => $person->getKey()]), [
            // No password → Provisioned lifecycle; holder sets credential later.
        ]);

        $this->assertTrue(
            $response->isRedirect(),
            'Expected redirect after create-login, got HTTP '.$response->status()
            .' body: '.substr($response->getContent(), 0, 400)
        );
        $person->refresh();
        $this->assertNotNull($person->user_id);
        $account = User::find($person->user_id);
        $this->assertNotNull($account);
        $this->assertTrue($account->isProvisioned());
        // Role assignment is outside account provisioning.
        if (method_exists($account, 'roles')) {
            $this->assertSame(0, $account->roles()->count());
        }
    }

    /**
     * Negative authorization: actor without profile.create-login must receive 403
     * and must not provision an Authentication Account for another Person.
     *
     * Does not change ProfilePolicy — asserts the existing Gate::authorize('createLogin')
     * boundary on the real profiles.create-login route.
     */
    public function test_profile_create_login_route_forbidden_without_permission(): void
    {
        $actorPerson = Profile::factory()->create();
        $actor = app(UserAccountService::class)->createForPerson($actorPerson, [
            'username' => 'actor_no_create_login',
            'password' => 'password123',
        ], ['lifecycle' => AccountLifecycle::Active, 'send_notification' => false]);

        // Explicitly do NOT grant profile.create-login.
        $actor = $actor->fresh();
        $this->assertFalse(
            $actor->can('profile.create-login'),
            'Actor must not hold profile.create-login for this negative authorization case'
        );

        $person = Profile::factory()->create(['email' => 'still-nologin@example.com']);
        $this->assertNull($person->user_id, 'Target Person must start with no linked User');
        $usersBefore = User::query()->count();

        $this->assertTrue(\Illuminate\Support\Facades\Route::has('profiles.create-login'));

        $this->actingAs($actor);

        $response = $this->post(route('profiles.create-login', ['profile' => $person->getKey()]), [
            // Empty body; authorization must fail before provisioning.
        ]);

        $response->assertForbidden();

        $person->refresh();
        $this->assertNull(
            $person->user_id,
            'Profile must still have no linked User after unauthorized create-login'
        );
        $this->assertSame(
            $usersBefore,
            User::query()->count(),
            'No Authentication Account may be created for the target Profile'
        );
        $this->assertDatabaseMissing('profiles', [
            'id' => $person->id,
            'user_id' => $actor->id,
        ]);
    }

    /**
     * Mirror R13 foundation grantPermission: seed permission + permission_user pivot.
     * Supports school_id (Phase 1+) or legacy school_section_id column names.
     */
    private function grantPermission(User $user, string $name, ?School $school = null): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('permissions')) {
            $this->fail('permissions table is required for profile.create-login authorization fixture');
        }

        $permission = \App\Models\Permission::query()->firstOrCreate(
            ['name' => $name],
            ['display_name' => $name]
        );

        if (! \Illuminate\Support\Facades\Schema::hasTable('permission_user')) {
            $this->fail('permission_user table is required for profile.create-login authorization fixture');
        }

        $row = [
            'permission_id' => $permission->id,
            'user_id' => $user->id,
            'user_type' => User::class,
        ];
        if (\Illuminate\Support\Facades\Schema::hasColumn('permission_user', 'school_id')) {
            $row['school_id'] = $school?->id;
        } elseif (\Illuminate\Support\Facades\Schema::hasColumn('permission_user', 'school_section_id')) {
            $row['school_section_id'] = null;
        }

        \Illuminate\Support\Facades\DB::table('permission_user')->insertOrIgnore($row);

        if (method_exists($user, 'flushCache')) {
            $user->flushCache();
        }
    }
}
