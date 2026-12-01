<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Revoke other sessions and API tokens after credential-changing operations.
 *
 * Supported mechanisms:
 * - Laravel database session driver: delete rows in `sessions` for this user_id
 *   (optionally preserving the current Laravel session id).
 * - Sanctum personal access tokens when the table exists.
 * - DeviceTracker `device_sessions`: finish rows for this user, excluding the
 *   DeviceTracker session UUID from the request cookie (parameter
 *   config('devices.transports.session_id.parameter'), default laravel_session_id).
 *   device_sessions.uuid is the DeviceTracker session id — not the Laravel session id.
 *
 * Outcome codes (truthful reporting):
 * - complete: every attempted supported operation succeeded
 * - partial: at least one supported operation failed or was skipped due to driver limits
 * - failed: a required operation threw and nothing useful was revoked
 * - unsupported: no supported store exists (e.g. file sessions + no device_sessions)
 *
 * Limitations: file/cookie Laravel session drivers cannot enumerate other server-side
 * sessions; those clients remain until natural expiry.
 */
class SessionRevocationService
{
    public const OUTCOME_COMPLETE = 'complete';

    public const OUTCOME_PARTIAL = 'partial';

    public const OUTCOME_FAILED = 'failed';

    public const OUTCOME_UNSUPPORTED = 'unsupported';

    /**
     * @return array{outcome: string, details: array<string, string>}
     */
    public function revokeOtherSessionsAndTokens(User $user, ?string $currentLaravelSessionId = null, ?Request $request = null): array
    {
        return $this->run($user, preserveLaravelSessionId: $currentLaravelSessionId, finishAllDevices: false, request: $request);
    }

    /**
     * Offline recovery: revoke every server-side session and device record.
     *
     * @return array{outcome: string, details: array<string, string>}
     */
    public function revokeAllSessionsAndTokens(User $user, ?Request $request = null): array
    {
        return $this->run($user, preserveLaravelSessionId: null, finishAllDevices: true, request: $request);
    }

    /**
     * @return array{outcome: string, details: array<string, string>}
     */
    protected function run(User $user, ?string $preserveLaravelSessionId, bool $finishAllDevices, ?Request $request): array
    {
        $details = [];
        $attempted = 0;
        $succeeded = 0;
        $failed = 0;

        // Laravel sessions table
        if (Schema::hasTable('sessions')) {
            $attempted++;
            try {
                $q = DB::table('sessions')->where('user_id', $user->id);
                if ($preserveLaravelSessionId !== null && $preserveLaravelSessionId !== '') {
                    $q->where('id', '!=', $preserveLaravelSessionId);
                }
                $q->delete();
                $details['laravel_sessions'] = 'ok';
                $succeeded++;
            } catch (\Throwable $e) {
                $details['laravel_sessions'] = 'failed: '.$e->getMessage();
                $failed++;
                Log::warning('Session revocation (sessions table) failed: '.$e->getMessage());
            }
        } else {
            $details['laravel_sessions'] = 'unsupported_or_absent';
        }

        // Sanctum
        if (Schema::hasTable('personal_access_tokens')) {
            $attempted++;
            try {
                DB::table('personal_access_tokens')
                    ->where('tokenable_type', User::class)
                    ->where('tokenable_id', $user->id)
                    ->delete();
                $details['sanctum_tokens'] = 'ok';
                $succeeded++;
            } catch (\Throwable $e) {
                $details['sanctum_tokens'] = 'failed: '.$e->getMessage();
                $failed++;
                Log::warning('Session revocation (Sanctum tokens) failed: '.$e->getMessage());
            }
        } else {
            $details['sanctum_tokens'] = 'absent';
        }

        // DeviceTracker device_sessions (uuid = DeviceTracker session id from cookie)
        if (Schema::hasTable('device_sessions')) {
            $attempted++;
            try {
                $this->finishDeviceSessions($user, $finishAllDevices, $request);
                $details['device_sessions'] = 'ok';
                $succeeded++;
            } catch (\Throwable $e) {
                $details['device_sessions'] = 'failed: '.$e->getMessage();
                $failed++;
                Log::warning('Session revocation (device_sessions) failed: '.$e->getMessage());
            }
        } else {
            $details['device_sessions'] = 'absent';
        }

        if ($attempted === 0) {
            return ['outcome' => self::OUTCOME_UNSUPPORTED, 'details' => $details];
        }
        if ($failed === 0 && $succeeded === $attempted) {
            return ['outcome' => self::OUTCOME_COMPLETE, 'details' => $details];
        }
        if ($succeeded === 0 && $failed > 0) {
            return ['outcome' => self::OUTCOME_FAILED, 'details' => $details];
        }

        return ['outcome' => self::OUTCOME_PARTIAL, 'details' => $details];
    }

    /**
     * DeviceTracker stores its own session UUID on device_sessions.uuid and transports
     * it via the cookie named in config devices.transports.session_id.parameter
     * (default: laravel_session_id). That is distinct from Laravel's session id.
     */
    protected function finishDeviceSessions(User $user, bool $finishAll, ?Request $request): void
    {
        $q = DB::table('device_sessions')
            ->where('user_id', $user->id)
            ->whereNull('finished_at');

        if (! $finishAll && $request !== null) {
            $param = (string) config('devices.transports.session_id.parameter', 'laravel_session_id');
            $currentDeviceSessionUuid = $request->cookie($param)
                ?? $request->header($param)
                ?? null;
            if (is_string($currentDeviceSessionUuid) && $currentDeviceSessionUuid !== '') {
                $q->where('uuid', '!=', $currentDeviceSessionUuid);
            }
            // If we cannot identify the current DeviceTracker session, do not finish all
            // rows — that would kill the current device record. Leave them intact and
            // rely on Laravel session + token revocation for the security boundary.
            else {
                return;
            }
        }

        $now = now();
        $q->update([
            'finished_at' => $now,
            'status' => 'finished',
            'last_activity_at' => $now,
        ]);
    }
}
