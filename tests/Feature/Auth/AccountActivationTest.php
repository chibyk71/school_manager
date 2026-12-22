<?php

namespace Tests\Feature\Auth;

use App\Enums\Auth\AccountLifecycle;
use App\Models\Auth\AccountActivationCredential;
use App\Models\Profile;
use App\Models\User;
use App\Notifications\AccountCreatedNotification;
use App\Services\UserManagement\UserAccountService;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AccountActivationTest extends TestCase
{
    use RefreshDatabase;

    private UserAccountService $accounts;

    protected function setUp(): void
    {
        parent::setUp();
        // Inertia guest pages pull app.blade.php / Vite; CI and local test runs
        // often lack public/build/manifest.json. Match other Auth HTTP tests.
        $this->withoutVite();
        $this->accounts = app(UserAccountService::class);
    }

    public function test_provisioned_create_issues_credential_and_sends_activation_link(): void
    {
        Notification::fake();

        $person = Profile::factory()->create(['email' => 'activate-me@example.com']);
        $account = $this->accounts->createForPerson(
            $person,
            ['username' => 'activate_me'],
            ['lifecycle' => AccountLifecycle::Provisioned, 'send_notification' => true]
        );

        $this->assertTrue($account->isProvisioned());
        $this->assertNull($account->password);

        $this->assertDatabaseCount('account_activation_credentials', 1);
        $credential = AccountActivationCredential::first();
        $this->assertNotNull($credential);
        $this->assertNull($credential->consumed_at);
        $this->assertNull($credential->invalidated_at);
        $this->assertTrue($credential->expires_at->isFuture());

        Notification::assertSentOnDemand(
            AccountCreatedNotification::class,
            function (AccountCreatedNotification $notification) {
                return $notification->activationUrl !== null
                    && str_contains($notification->activationUrl, '/activate-account/');
            }
        );
    }

    public function test_active_create_does_not_issue_activation_credential(): void
    {
        Notification::fake();

        $person = Profile::factory()->create(['email' => 'active@example.com']);
        $this->accounts->createForPerson(
            $person,
            ['username' => 'active_user', 'password' => 'password123'],
            ['lifecycle' => AccountLifecycle::Active, 'send_notification' => true]
        );

        $this->assertDatabaseCount('account_activation_credentials', 0);

        Notification::assertSentOnDemand(
            AccountCreatedNotification::class,
            function (AccountCreatedNotification $notification) {
                return $notification->activationUrl === null;
            }
        );
    }

    public function test_get_activation_form_does_not_consume_token(): void
    {
        $person = Profile::factory()->create(['email' => 'form@example.com']);
        $account = $this->accounts->createForPerson(
            $person,
            ['username' => 'form_user'],
            ['lifecycle' => AccountLifecycle::Provisioned, 'send_notification' => false]
        );
        $raw = $this->accounts->issueActivationCredential($account);

        $response = $this->get(route('account.activate', ['token' => $raw]));
        $response->assertOk();

        $credential = AccountActivationCredential::where('user_id', $account->id)->first();
        $this->assertNull($credential->consumed_at);
        $this->assertNull($credential->invalidated_at);
    }

    public function test_post_activation_consumes_token_sets_password_and_activates(): void
    {
        $person = Profile::factory()->create(['email' => 'post@example.com']);
        $account = $this->accounts->createForPerson(
            $person,
            ['username' => 'post_user'],
            ['lifecycle' => AccountLifecycle::Provisioned, 'send_notification' => false]
        );
        $raw = $this->accounts->issueActivationCredential($account);

        $response = $this->post(route('account.activate.store'), [
            'token' => $raw,
            'password' => 'SecurePass1',
            'password_confirmation' => 'SecurePass1',
        ]);

        $response->assertRedirect(route('login'));

        $account->refresh();
        $this->assertTrue($account->isActiveLifecycle());
        $this->assertTrue(Hash::check('SecurePass1', $account->password));
        $this->assertNull($account->auth_email_verified_at);

        $credential = AccountActivationCredential::where('user_id', $account->id)->first();
        $this->assertNotNull($credential->consumed_at);

        // Single-use: second attempt fails
        $this->post(route('account.activate.store'), [
            'token' => $raw,
            'password' => 'AnotherPass1',
            'password_confirmation' => 'AnotherPass1',
        ])->assertSessionHasErrors('token');
    }

    public function test_resend_invalidates_previous_credential(): void
    {
        $person = Profile::factory()->create(['email' => 'resend@example.com']);
        $account = $this->accounts->createForPerson(
            $person,
            ['username' => 'resend_user'],
            ['lifecycle' => AccountLifecycle::Provisioned, 'send_notification' => false]
        );

        $first = $this->accounts->issueActivationCredential($account);
        $second = $this->accounts->resendActivationCredential($account);

        $this->assertNotSame($first, $second);
        $this->assertNull($this->accounts->findUsableActivationCredential($first));
        $this->assertNotNull($this->accounts->findUsableActivationCredential($second));
    }

    public function test_expired_credential_cannot_activate(): void
    {
        $person = Profile::factory()->create(['email' => 'expired@example.com']);
        $account = $this->accounts->createForPerson(
            $person,
            ['username' => 'expired_user'],
            ['lifecycle' => AccountLifecycle::Provisioned, 'send_notification' => false]
        );
        $raw = $this->accounts->issueActivationCredential($account, ttlMinutes: 60);

        AccountActivationCredential::where('user_id', $account->id)
            ->update(['expires_at' => now()->subMinute()]);

        $this->expectException(ValidationException::class);
        $this->accounts->activateWithCredential($raw, 'SecurePass1');
    }

    public function test_provisioned_account_still_cannot_authenticate_before_activation(): void
    {
        $person = Profile::factory()->create(['email' => 'block@example.com']);
        $account = $this->accounts->createForPerson(
            $person,
            ['username' => 'blocked_user'],
            ['lifecycle' => AccountLifecycle::Provisioned, 'send_notification' => false]
        );

        $this->assertFalse($account->lifecycle->canAuthenticate());
        $this->assertFalse($account->canAuthenticate());
    }

    public function test_activation_does_not_auto_login(): void
    {
        $person = Profile::factory()->create(['email' => 'nologin@example.com']);
        $account = $this->accounts->createForPerson(
            $person,
            ['username' => 'nologin_user'],
            ['lifecycle' => AccountLifecycle::Provisioned, 'send_notification' => false]
        );
        $raw = $this->accounts->issueActivationCredential($account);

        $this->post(route('account.activate.store'), [
            'token' => $raw,
            'password' => 'SecurePass1',
            'password_confirmation' => 'SecurePass1',
        ])->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_successful_provisioned_create_persists_account_and_credential_when_notifying(): void
    {
        // Credential issuance runs outside the notification try/catch. A successful
        // create with send_notification therefore always leaves both the account and
        // a usable credential, independent of later mail delivery outcome.
        Notification::fake();

        $person = Profile::factory()->create(['email' => 'persist@example.com']);
        $account = $this->accounts->createForPerson(
            $person,
            ['username' => 'persist_user'],
            ['lifecycle' => AccountLifecycle::Provisioned, 'send_notification' => true]
        );

        $this->assertDatabaseHas('users', ['id' => $account->id, 'lifecycle' => 'provisioned']);
        $this->assertDatabaseCount('account_activation_credentials', 1);
        $this->assertNotNull(
            AccountActivationCredential::query()
                ->where('user_id', $account->id)
                ->whereNull('consumed_at')
                ->whereNull('invalidated_at')
                ->first()
        );
    }

    public function test_notification_delivery_failure_does_not_roll_back_account_or_credential(): void
    {
        // Force a real delivery-path failure: AnonymousNotifiable::notify() resolves
        // the notification Dispatcher. Replace it so send() throws. createForPerson
        // must keep the Provisioned account and usable credential and only log
        // user_id + exception class (never token/URL).
        $warnings = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$warnings): void {
            if ($event->level === 'warning') {
                $warnings[] = $event;
            }
        });

        $this->app->instance(Dispatcher::class, new class implements Dispatcher
        {
            public function send(mixed $notifiables, mixed $notification): void
            {
                throw new \RuntimeException('mailer down');
            }

            public function sendNow(mixed $notifiables, mixed $notification, ?array $channels = null): void
            {
                throw new \RuntimeException('mailer down');
            }
        });

        $person = Profile::factory()->create(['email' => 'delivery-fail@example.com']);

        $account = $this->accounts->createForPerson(
            $person,
            ['username' => 'delivery_fail_user'],
            ['lifecycle' => AccountLifecycle::Provisioned, 'send_notification' => true]
        );

        $this->assertDatabaseHas('users', [
            'id' => $account->id,
            'username' => 'delivery_fail_user',
            'lifecycle' => AccountLifecycle::Provisioned->value,
        ]);

        $credential = AccountActivationCredential::query()
            ->where('user_id', $account->id)
            ->first();

        $this->assertNotNull($credential);
        $this->assertNull($credential->consumed_at);
        $this->assertNull($credential->invalidated_at);
        $this->assertTrue($credential->expires_at->isFuture());
        $this->assertTrue($credential->isUsable());

        $this->assertNotEmpty($warnings, 'Expected a warning log for notification delivery failure');
        $matched = false;
        foreach ($warnings as $event) {
            $message = (string) $event->message;
            $context = $event->context ?? [];
            $serialized = $message.' '.json_encode($context);

            $this->assertStringNotContainsString('/activate-account/', $serialized);
            $this->assertStringNotContainsString('delivery_fail_user', $serialized);

            if (str_contains($message, 'Account created notification failed')) {
                $matched = true;
                $this->assertSame(\RuntimeException::class, $context['exception'] ?? null);
                $this->assertSame($account->id, $context['user_id'] ?? null);
            }
        }
        $this->assertTrue($matched, 'Expected Account created notification failed warning with exception class only');
    }

    public function test_credential_issuance_failure_rolls_back_account_creation(): void
    {
        Notification::fake();

        $person = Profile::factory()->create(['email' => 'rollback@example.com']);

        // Force issueActivationCredential to fail after user insert by making the
        // credentials table unavailable mid-flight is heavy; instead stub the service
        // method via a subclass binding for this test.
        $failing = new class (app(UserAccountService::class)) extends UserAccountService {
            public function __construct(private UserAccountService $inner)
            {}

            public function issueActivationCredential(User $account, int $ttlMinutes = 72 * 60): string
            {
                throw new \RuntimeException('credential store unavailable');
            }

            public function createForPerson(Profile $person, array $data = [], array $options = []): User
            {
                // Delegate to real implementation but with this instance's issueActivationCredential.
                // Simpler: call parent through composition by reusing production class with override.
                return parent::createForPerson($person, $data, $options);
            }
        };

        // Bind anonymous extension that only overrides issueActivationCredential.
        $this->app->instance(UserAccountService::class, new class extends UserAccountService {
            public function issueActivationCredential(User $account, int $ttlMinutes = 72 * 60): string
            {
                throw new \RuntimeException('credential store unavailable');
            }
        });

        $service = app(UserAccountService::class);

        try {
            $service->createForPerson(
                $person,
                ['username' => 'rollback_user'],
                ['lifecycle' => AccountLifecycle::Provisioned, 'send_notification' => true]
            );
            $this->fail('Expected credential issuance failure to propagate');
        } catch (\RuntimeException $e) {
            $this->assertSame('credential store unavailable', $e->getMessage());
        }

        $this->assertDatabaseMissing('users', ['username' => 'rollback_user']);
        $this->assertDatabaseCount('account_activation_credentials', 0);
    }

    public function test_http_resend_invalidates_previous_credential_and_is_non_enumerating(): void
    {
        Notification::fake();

        $person = Profile::factory()->create(['email' => 'http-resend@example.com']);
        $account = $this->accounts->createForPerson(
            $person,
            ['username' => 'http_resend_user'],
            ['lifecycle' => AccountLifecycle::Provisioned, 'send_notification' => false]
        );
        $first = $this->accounts->issueActivationCredential($account);

        $successMessage = 'If an activatable account exists for that username, a new activation link has been sent.';

        $known = $this->from(route('account.activate.resend.form'))
            ->post(route('account.activate.resend'), ['username' => 'http_resend_user']);
        $known->assertRedirect(route('account.activate.resend.form'));
        $known->assertSessionHas('status', $successMessage);

        $this->assertNull($this->accounts->findUsableActivationCredential($first));
        $this->assertSame(1, AccountActivationCredential::query()
            ->where('user_id', $account->id)
            ->whereNull('consumed_at')
            ->whereNull('invalidated_at')
            ->count());

        $unknown = $this->from(route('account.activate.resend.form'))
            ->post(route('account.activate.resend'), ['username' => 'no_such_user_xyz']);
        $unknown->assertRedirect(route('account.activate.resend.form'));
        $unknown->assertSessionHas('status', $successMessage);

        // Active account: same generic response, no new credential.
        $activePerson = Profile::factory()->create(['email' => 'already-active@example.com']);
        $this->accounts->createForPerson(
            $activePerson,
            ['username' => 'already_active', 'password' => 'password123'],
            ['lifecycle' => AccountLifecycle::Active, 'send_notification' => false]
        );
        $activeResponse = $this->from(route('account.activate.resend.form'))
            ->post(route('account.activate.resend'), ['username' => 'already_active']);
        $activeResponse->assertRedirect(route('account.activate.resend.form'));
        $activeResponse->assertSessionHas('status', $successMessage);
        $this->assertDatabaseCount('account_activation_credentials', 2); // only the provisioned user's rows
    }

    public function test_http_resend_no_email_account_does_not_enumerate(): void
    {
        Notification::fake();

        $person = Profile::factory()->create(['email' => null]);
        $this->accounts->createForPerson(
            $person,
            ['username' => 'no_email_user'],
            ['lifecycle' => AccountLifecycle::Provisioned, 'send_notification' => false]
        );

        $response = $this->from(route('account.activate.resend.form'))
            ->post(route('account.activate.resend'), ['username' => 'no_email_user']);

        $response->assertRedirect(route('account.activate.resend.form'));
        $response->assertSessionHas(
            'status',
            'If an activatable account exists for that username, a new activation link has been sent.'
        );
        $this->assertDatabaseCount('account_activation_credentials', 0);
    }

    public function test_http_resend_is_rate_limited(): void
    {
        Notification::fake();

        $person = Profile::factory()->create(['email' => 'throttle@example.com']);
        $this->accounts->createForPerson(
            $person,
            ['username' => 'throttle_user'],
            ['lifecycle' => AccountLifecycle::Provisioned, 'send_notification' => false]
        );

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('account.activate.resend'), ['username' => 'throttle_user'])
                ->assertRedirect();
        }

        $this->post(route('account.activate.resend'), ['username' => 'throttle_user'])
            ->assertSessionHasErrors('username');
    }

    public function test_concurrent_issuance_leaves_only_latest_credential_usable(): void
    {
        $person = Profile::factory()->create(['email' => 'concurrent@example.com']);
        $account = $this->accounts->createForPerson(
            $person,
            ['username' => 'concurrent_user'],
            ['lifecycle' => AccountLifecycle::Provisioned, 'send_notification' => false]
        );

        $tokens = [];
        for ($i = 0; $i < 3; $i++) {
            $tokens[] = $this->accounts->issueActivationCredential($account->fresh());
        }

        // Only the last token is usable; prior ones are invalidated.
        $this->assertNull($this->accounts->findUsableActivationCredential($tokens[0]));
        $this->assertNull($this->accounts->findUsableActivationCredential($tokens[1]));
        $this->assertNotNull($this->accounts->findUsableActivationCredential($tokens[2]));

        $usableCount = AccountActivationCredential::query()
            ->where('user_id', $account->id)
            ->whereNull('consumed_at')
            ->whereNull('invalidated_at')
            ->where('expires_at', '>', now())
            ->count();
        $this->assertSame(1, $usableCount);
    }
}
