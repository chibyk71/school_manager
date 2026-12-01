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
 * Outcome codes:
 * - complete: every attempted *effective* operation succeeded
 * - partial: mix of success and skip/fail among supported targets
 * - failed: every attempted effective operation failed
 * - unsupported: no effective revocation mechanism available for this config
 *
 * A database `sessions` table is only counted when the session driver is `database`.
 * DeviceTracker finish is only counted as success when rows were actually updated
 * (or finish-all ran); skipping because the current device session UUID is unknown
 * is recorded as `skipped_unknown_current_device`, not success.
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
        $effectiveAttempts = 0;
        $succeeded = 0;
        $failed = 0;

        $driver = (string) config('session.driver', 'file');

        if ($driver === 'database' && Schema::hasTable('sessions')) {
            $effectiveAttempts++;
            try {
                $q = DB::table('sessions')->where('user_id', $user->id);
                if ($preserveLaravelSessionId !== null && $preserveLaravelSessionId !== '') {
                    $q->where('id', '!=', $preserveLaravelSessionId);
                }
                $q->delete();
                $details['laravel_sessions'] = 'ok';
                $succeeded++;
            } catch (\Throwable $e) {
                $details['laravel_sessions'] = 'failed';
                $failed++;
                Log::warning('Session revocation (sessions table) failed', ['exception' => $e::class]);
            }
        } else {
            $details['laravel_sessions'] = $driver === 'database'
                ? 'table_absent'
                : 'unsupported_driver:'.$driver;
        }

        if (Schema::hasTable('personal_access_tokens')) {
            $effectiveAttempts++;
            try {
                DB::table('personal_access_tokens')
                    ->where('tokenable_type', User::class)
                    ->where('tokenable_id', $user->id)
                    ->delete();
                $details['sanctum_tokens'] = 'ok';
                $succeeded++;
            } catch (\Throwable $e) {
                $details['sanctum_tokens'] = 'failed';
                $failed++;
                Log::warning('Session revocation (Sanctum tokens) failed', ['exception' => $e::class]);
            }
        } else {
            $details['sanctum_tokens'] = 'absent';
        }

        if (Schema::hasTable('device_sessions')) {
            try {
                $deviceResult = $this->finishDeviceSessions($user, $finishAllDevices, $request);
                $details['device_sessions'] = $deviceResult;
                if ($deviceResult === 'ok') {
                    $effectiveAttempts++;
                    $succeeded++;
                } elseif ($deviceResult === 'failed') {
                    $effectiveAttempts++;
                    $failed++;
                }
                // skipped_* is neither success nor failure of an effective operation
            } catch (\Throwable $e) {
                $effectiveAttempts++;
                $details['device_sessions'] = 'failed';
                $failed++;
                Log::warning('Session revocation (device_sessions) failed', ['exception' => $e::class]);
            }
        } else {
            $details['device_sessions'] = 'absent';
        }

        if ($effectiveAttempts === 0) {
            return ['outcome' => self::OUTCOME_UNSUPPORTED, 'details' => $details];
        }
        if ($failed === 0 && $succeeded === $effectiveAttempts) {
            return ['outcome' => self::OUTCOME_COMPLETE, 'details' => $details];
        }
        if ($succeeded === 0 && $failed > 0) {
            return ['outcome' => self::OUTCOME_FAILED, 'details' => $details];
        }

        return ['outcome' => self::OUTCOME_PARTIAL, 'details' => $details];
    }

    /**
     * DeviceTracker session UUID is transported via cookie/header named by
     * config('devices.transports.session_id.parameter') (default laravel_session_id).
     * That UUID is device_sessions.uuid — not the Laravel session id.
     *
     * @return string ok|skipped_unknown_current_device|skipped_no_rows|failed
     */
    protected function finishDeviceSessions(User $user, bool $finishAll, ?Request $request): string
    {
        $q = DB::table('device_sessions')
            ->where('user_id', $user->id)
            ->whereNull('finished_at');

        if (! $finishAll) {
            if ($request === null) {
                return 'skipped_unknown_current_device';
            }
            $param = (string) config('devices.transports.session_id.parameter', 'laravel_session_id');
            $current = $request->cookie($param) ?? $request->header($param) ?? null;
            if (! is_string($current) || $current === '') {
                // Do not finish every row — that would kill the current device session.
                return 'skipped_unknown_current_device';
            }
            $q->where('uuid', '!=', $current);
        }

        $now = now();
        $affected = $q->update([
            'finished_at' => $now,
            'status' => 'finished',
            'last_activity_at' => $now,
        ]);

        return $affected >= 0 ? 'ok' : 'failed';
    }
}
