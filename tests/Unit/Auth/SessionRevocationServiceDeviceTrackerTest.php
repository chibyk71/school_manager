<?php

namespace Tests\Unit\Auth;

use App\Models\Profile;
use App\Models\User;
use App\Services\Auth\SessionRevocationService;
use App\Services\UserManagement\UserAccountService;
use App\Enums\Auth\AccountLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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

    public function test_missing_current_device_cookie_is_not_complete_when_device_sessions_exist(): void
    {
        if (! Schema::hasTable('device_sessions')) {
            $this->markTestSkipped('device_sessions table not present');
        }

        DB::table('device_sessions')->insert([
            'uuid' => 'device-session-a',
            'user_id' => $this->user->id,
            'device_uuid' => 'dev-a',
            'status' => 'active',
            'started_at' => now(),
            'last_activity_at' => now(),
        ]);

        $request = Request::create('/password', 'PUT');
        $outcome = $this->service->revokeOtherSessionsAndTokens($this->user, 'current-laravel-sid', $request);

        $this->assertNotSame(SessionRevocationService::OUTCOME_COMPLETE, $outcome['outcome']);
        $this->assertSame('skipped_unknown_current_device', $outcome['details']['device_sessions']);
        $this->assertDatabaseHas('device_sessions', [
            'uuid' => 'device-session-a',
            'finished_at' => null,
        ]);
    }

    public function test_known_current_device_uuid_preserves_current_and_finishes_others(): void
    {
        if (! Schema::hasTable('device_sessions')) {
            $this->markTestSkipped('device_sessions table not present');
        }

        DB::table('device_sessions')->insert([
            [
                'uuid' => 'keep-me',
                'user_id' => $this->user->id,
                'device_uuid' => 'dev-keep',
                'status' => 'active',
                'started_at' => now(),
                'last_activity_at' => now(),
            ],
            [
                'uuid' => 'finish-me',
                'user_id' => $this->user->id,
                'device_uuid' => 'dev-other',
                'status' => 'active',
                'started_at' => now(),
                'last_activity_at' => now(),
            ],
        ]);

        $param = (string) config('devices.transports.session_id.parameter', 'laravel_session_id');
        $request = Request::create('/password', 'PUT');
        $request->cookies->set($param, 'keep-me');

        $outcome = $this->service->revokeOtherSessionsAndTokens($this->user, 'laravel-sid', $request);

        $this->assertSame('ok', $outcome['details']['device_sessions']);
        $this->assertNull(DB::table('device_sessions')->where('uuid', 'keep-me')->value('finished_at'));
        $this->assertNotNull(DB::table('device_sessions')->where('uuid', 'finish-me')->value('finished_at'));
    }

    public function test_offline_recovery_finishes_all_device_sessions(): void
    {
        if (! Schema::hasTable('device_sessions')) {
            $this->markTestSkipped('device_sessions table not present');
        }

        DB::table('device_sessions')->insert([
            [
                'uuid' => 'rec-a',
                'user_id' => $this->user->id,
                'device_uuid' => 'dev-a',
                'status' => 'active',
                'started_at' => now(),
                'last_activity_at' => now(),
            ],
            [
                'uuid' => 'rec-b',
                'user_id' => $this->user->id,
                'device_uuid' => 'dev-b',
                'status' => 'active',
                'started_at' => now(),
                'last_activity_at' => now(),
            ],
        ]);

        $outcome = $this->service->revokeAllSessionsAndTokens($this->user);

        $this->assertSame('ok', $outcome['details']['device_sessions']);
        $this->assertSame(0, DB::table('device_sessions')->where('user_id', $this->user->id)->whereNull('finished_at')->count());
    }
}
