<?php

namespace Tests\Feature\Auth;

use App\Enums\Auth\AccountLifecycle;
use App\Models\Auth\AccountActivationCredential;
use App\Models\Profile;
use App\Models\User;
use App\Notifications\AccountCreatedNotification;
use App\Services\UserManagement\UserAccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
