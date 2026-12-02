<?php

namespace Tests\Unit\Auth;

use App\Enums\Auth\AccountLifecycle;
use App\Models\Profile;
use App\Models\User;
use App\Services\Auth\SessionRevocationService;
use App\Services\UserManagement\UserAccountService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * DeviceTracker participation in SessionRevocationService aggregate outcomes.
 */
class SessionRevocationServiceDeviceTrackerTest extends TestCase
{
    use RefreshDatabase;

    private SessionRevocationService $service;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'database', 'session.table' => 'sessions']);
        $this->service = app(SessionRevocationService::class);

        $person = Profile::factory()->create(['email' => 'dt-rev@test.com']);
        $this->user = app(UserAccountService::class)->createForPerson($person, [
            'username' => 'dt_rev_user',
            'password' => 'password123',
        ], [
            'lifecycle' => AccountLifecycle::Active,
            'send_notification' => false,
            'force_password_change' => false,
        ]);
    }

    private function insertDeviceSession(User $user, string $uuid, string $deviceUuid = 'dev'): void
    {
        DB::table('device_sessions')->insert([
            'uuid' => $uuid,
            'user_id' => $user->id,
            'device_uuid' => $deviceUuid,
            'status' => 'active',
            'started_at' => now(),
            'last_activity_at' => now(),
        ]);
    }

    private function requestWithDeviceSession(?string $uuid): Request
    {
        $request = Request::create('/password', 'PUT');
        if ($uuid !== null) {
            $param = (string) config('devices.transports.session_id.parameter', 'laravel_session_id');
            $request->cookies->set($param, $uuid);
        }

        return $request;
    }

    public function test_missing_current_device_cookie_is_not_complete_when_device_sessions_exist(): void
    {
        if (! Schema::hasTable('device_sessions')) {
            $this->markTestSkipped('device_sessions table not present');
        }

        $this->insertDeviceSession($this->user, 'device-session-a', 'dev-a');

        $outcome = $this->service->revokeOtherSessionsAndTokens(
            $this->user,
            'current-laravel-sid',
            $this->requestWithDeviceSession(null)
        );

        $this->assertNotSame(SessionRevocationService::OUTCOME_COMPLETE, $outcome['outcome']);
        $this->assertSame('skipped_unknown_current_device', $outcome['details']['device_sessions']);
        $this->assertNull(DB::table('device_sessions')->where('uuid', 'device-session-a')->value('finished_at'));
    }

    public function test_stale_or_invalid_uuid_finishes_no_device_sessions(): void
    {
        if (! Schema::hasTable('device_sessions')) {
            $this->markTestSkipped('device_sessions table not present');
        }

        $this->insertDeviceSession($this->user, 'real-active', 'dev-real');

        $outcome = $this->service->revokeOtherSessionsAndTokens(
            $this->user,
            'laravel-sid',
            $this->requestWithDeviceSession('not-a-real-session-uuid')
        );

        $this->assertSame('skipped_unknown_current_device', $outcome['details']['device_sessions']);
        $this->assertNotSame(SessionRevocationService::OUTCOME_COMPLETE, $outcome['outcome']);
        $this->assertNull(DB::table('device_sessions')->where('uuid', 'real-active')->value('finished_at'));
    }

    public function test_uuid_belonging_to_another_user_finishes_no_rows(): void
    {
        if (! Schema::hasTable('device_sessions')) {
            $this->markTestSkipped('device_sessions table not present');
        }

        $otherPerson = Profile::factory()->create(['email' => 'dt-other@test.com']);
        $other = app(UserAccountService::class)->createForPerson($otherPerson, [
            'username' => 'dt_other_user',
            'password' => 'password123',
        ], [
            'lifecycle' => AccountLifecycle::Active,
            'send_notification' => false,
            'force_password_change' => false,
        ]);

        $this->insertDeviceSession($this->user, 'mine-active', 'dev-mine');
        $this->insertDeviceSession($other, 'theirs-active', 'dev-theirs');

        $outcome = $this->service->revokeOtherSessionsAndTokens(
            $this->user,
            'laravel-sid',
            $this->requestWithDeviceSession('theirs-active')
        );

        $this->assertSame('skipped_unknown_current_device', $outcome['details']['device_sessions']);
        $this->assertNotSame(SessionRevocationService::OUTCOME_COMPLETE, $outcome['outcome']);
        $this->assertNull(DB::table('device_sessions')->where('uuid', 'mine-active')->value('finished_at'));
        $this->assertNull(DB::table('device_sessions')->where('uuid', 'theirs-active')->value('finished_at'));
    }

    public function test_known_current_device_uuid_preserves_current_and_finishes_others(): void
    {
        if (! Schema::hasTable('device_sessions')) {
            $this->markTestSkipped('device_sessions table not present');
        }

        $this->insertDeviceSession($this->user, 'keep-me', 'dev-keep');
        $this->insertDeviceSession($this->user, 'finish-me', 'dev-other');

        $outcome = $this->service->revokeOtherSessionsAndTokens(
            $this->user,
            'laravel-sid',
            $this->requestWithDeviceSession('keep-me')
        );

        $this->assertSame('ok', $outcome['details']['device_sessions']);
        $this->assertNull(DB::table('device_sessions')->where('uuid', 'keep-me')->value('finished_at'));
        $this->assertNotNull(DB::table('device_sessions')->where('uuid', 'finish-me')->value('finished_at'));
    }

    public function test_offline_recovery_finishes_all_device_sessions(): void
    {
        if (! Schema::hasTable('device_sessions')) {
            $this->markTestSkipped('device_sessions table not present');
        }

        $this->insertDeviceSession($this->user, 'rec-a', 'dev-a');
        $this->insertDeviceSession($this->user, 'rec-b', 'dev-b');

        $outcome = $this->service->revokeAllSessionsAndTokens($this->user);

        $this->assertSame('ok', $outcome['details']['device_sessions']);
        $this->assertSame(
            0,
            DB::table('device_sessions')->where('user_id', $this->user->id)->whereNull('finished_at')->count()
        );
        if (($outcome['details']['laravel_sessions'] ?? '') === 'ok'
            && ($outcome['details']['sanctum_tokens'] ?? '') !== 'failed'
        ) {
            $this->assertTrue(SessionRevocationService::isRecoveryEligible($outcome));
        }
    }

    public function test_device_tracker_update_failure_is_reported_and_not_complete(): void
    {
        if (! Schema::hasTable('device_sessions')) {
            $this->markTestSkipped('device_sessions table not present');
        }

        $this->insertDeviceSession($this->user, 'fail-row', 'dev-fail');

        // Capture warning logs without Log::fake() (unsupported when Log resolves to Monolog\Logger).
        $warnings = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$warnings): void {
            if ($event->level === 'warning') {
                $warnings[] = [
                    'message' => (string) $event->message,
                    'context' => $event->context,
                ];
            }
        });

        // Force a genuine query failure on the production update path (status column is written).
        // Ownership exists-check still succeeds; only the UPDATE throws.
        Schema::table('device_sessions', function (Blueprint $table): void {
            $table->dropColumn('status');
        });

        $outcome = $this->service->revokeOtherSessionsAndTokens(
            $this->user,
            'laravel-sid',
            $this->requestWithDeviceSession('fail-row')
        );

        $this->assertSame('failed', $outcome['details']['device_sessions']);
        $this->assertNotSame(SessionRevocationService::OUTCOME_COMPLETE, $outcome['outcome']);
        $this->assertFalse(SessionRevocationService::isRecoveryEligible($outcome));

        // Row must remain unfinished (update never applied).
        $this->assertNull(
            DB::table('device_sessions')->where('uuid', 'fail-row')->value('finished_at')
        );

        $deviceTrackerLogs = array_values(array_filter(
            $warnings,
            static fn (array $w): bool => str_contains($w['message'], 'DeviceTracker finish update failed')
        ));
        $this->assertNotEmpty($deviceTrackerLogs, 'Expected DeviceTracker finish update failure warning');

        foreach ($deviceTrackerLogs as $entry) {
            $context = $entry['context'];
            $this->assertArrayHasKey('exception', $context);
            $this->assertIsString($context['exception']);

            // Only exception class — no credentials, UUIDs, session IDs, or query bindings.
            $this->assertSame(['exception'], array_keys($context));
            $serialized = strtolower($entry['message'].' '.json_encode($context));
            $this->assertStringNotContainsString('fail-row', $serialized);
            $this->assertStringNotContainsString('dev-fail', $serialized);
            $this->assertStringNotContainsString('laravel-sid', $serialized);
            $this->assertStringNotContainsString('password', $serialized);
            $this->assertStringNotContainsString('binding', $serialized);
            $this->assertStringNotContainsString('sql', $serialized);
        }
    }
}
