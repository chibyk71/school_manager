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
 * - complete: every required, supportable mechanism succeeded
 * - partial: mix of success, failure, or required-skip among mechanisms
 * - failed: every attempted required mechanism failed
 * - incomplete_unsupported: a required authentication store cannot be revoked with
 *   the configured backend (e.g. file/cookie session driver), or a required
 *   DeviceTracker revocation was skipped because the current device UUID was unknown.
 *
 * When `device_sessions` exists it is a configured store:
 * - Voluntary/mandatory password change: finish other device sessions only when the
 *   current DeviceTracker session UUID is known and owned by the user; otherwise
 *   report skip (not complete) without finishing any rows.
 * - Offline recovery: finish all device sessions for the user.
 *
 * Laravel sessions are only deleted when session.driver is `database`, using
 * config('session.table') and config('session.connection').
 * Absent optional stores (no Sanctum table, no device_sessions table) are not failures.
 */
class SessionRevocationService
{
    public const OUTCOME_COMPLETE = 'complete';

    public const OUTCOME_PARTIAL = 'partial';

    public const OUTCOME_FAILED = 'failed';

    /** @deprecated Prefer OUTCOME_INCOMPLETE_UNSUPPORTED. */
    public const OUTCOME_UNSUPPORTED = 'incomplete_unsupported';

    public const OUTCOME_INCOMPLETE_UNSUPPORTED = 'incomplete_unsupported';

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
     * Offline recovery may complete only when every required mechanism fully succeeded.
     */
    public static function isRecoveryEligible(array $outcome): bool
    {
        return ($outcome['outcome'] ?? '') === self::OUTCOME_COMPLETE;
    }

    /**
     * @return array{outcome: string, details: array<string, string>}
     */
    protected function run(User $user, ?string $preserveLaravelSessionId, bool $finishAllDevices, ?Request $request): array
    {
        $details = [];
        $requiredAttempts = 0;
        $succeeded = 0;
        $failed = 0;
        $skippedRequired = 0;
        $hasUnsupportedRequired = false;

        $driver = (string) config('session.driver', 'file');
        $sessionTable = (string) config('session.table', 'sessions');
        $sessionConnection = config('session.connection');

        if ($driver === 'database') {
            $conn = $sessionConnection ? DB::connection($sessionConnection) : DB::connection();
            if (Schema::connection($conn->getName())->hasTable($sessionTable)) {
                $requiredAttempts++;
                try {
                    $q = $conn->table($sessionTable)->where('user_id', $user->id);
                    if ($preserveLaravelSessionId !== null && $preserveLaravelSessionId !== '') {
                        $q->where('id', '!=', $preserveLaravelSessionId);
                    }
                    $q->delete();
                    $details['laravel_sessions'] = 'ok';
                    $succeeded++;
                } catch (\Throwable $e) {
                    $details['laravel_sessions'] = 'failed';
                    $failed++;
                    Log::warning('Session revocation (sessions table) failed', [
                        'exception' => $e::class,
                        'table' => $sessionTable,
                        'connection' => $conn->getName(),
                    ]);
                }
            } else {
                $hasUnsupportedRequired = true;
                $details['laravel_sessions'] = 'table_absent:'.$sessionTable;
            }
        } else {
            $hasUnsupportedRequired = true;
            $details['laravel_sessions'] = 'unsupported_driver:'.$driver;
        }

        if (Schema::hasTable('personal_access_tokens')) {
            $requiredAttempts++;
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

        // device_sessions table present ⇒ DeviceTracker is a configured store and must
        // participate in the aggregate outcome (not silently omitted).
        if (Schema::hasTable('device_sessions')) {
            try {
                $deviceResult = $this->finishDeviceSessions($user, $finishAllDevices, $request);
                $details['device_sessions'] = $deviceResult;

                if ($deviceResult === 'ok') {
                    $requiredAttempts++;
                    $succeeded++;
                } elseif ($deviceResult === 'failed') {
                    $requiredAttempts++;
                    $failed++;
                } elseif ($deviceResult === 'skipped_unknown_current_device') {
                    // Required DeviceTracker revocation was not performed — cannot be complete.
                    $requiredAttempts++;
                    $skippedRequired++;
                }
            } catch (\Throwable $e) {
                $requiredAttempts++;
                $details['device_sessions'] = 'failed';
                $failed++;
                Log::warning('Session revocation (device_sessions) failed', ['exception' => $e::class]);
            }
        } else {
            $details['device_sessions'] = 'absent';
        }

        if ($hasUnsupportedRequired) {
            if ($failed > 0 || $skippedRequired > 0) {
                return ['outcome' => self::OUTCOME_PARTIAL, 'details' => $details];
            }

            return ['outcome' => self::OUTCOME_INCOMPLETE_UNSUPPORTED, 'details' => $details];
        }

        if ($skippedRequired > 0) {
            // DeviceTracker store exists but current UUID unknown/invalid — incomplete, not complete.
            if ($failed > 0) {
                return ['outcome' => self::OUTCOME_PARTIAL, 'details' => $details];
            }
            if ($succeeded > 0) {
                return ['outcome' => self::OUTCOME_PARTIAL, 'details' => $details];
            }

            return ['outcome' => self::OUTCOME_INCOMPLETE_UNSUPPORTED, 'details' => $details];
        }

        if ($requiredAttempts === 0) {
            return ['outcome' => self::OUTCOME_INCOMPLETE_UNSUPPORTED, 'details' => $details];
        }
        if ($failed === 0 && $succeeded === $requiredAttempts) {
            return ['outcome' => self::OUTCOME_COMPLETE, 'details' => $details];
        }
        if ($succeeded === 0 && $failed > 0) {
            return ['outcome' => self::OUTCOME_FAILED, 'details' => $details];
        }

        return ['outcome' => self::OUTCOME_PARTIAL, 'details' => $details];
    }

    /**
     * Resolve current DeviceTracker session UUID from configured transport only
     * (cookie, then header for the parameter in devices.transports.session_id).
     *
     * @return string ok|skipped_unknown_current_device|failed
     */
    protected function finishDeviceSessions(User $user, bool $finishAll, ?Request $request): string
    {
        $q = DB::table('device_sessions')
            ->where('user_id', $user->id)
            ->whereNull('finished_at');

        if (! $finishAll) {
            $current = $this->resolveCurrentDeviceSessionUuid($request);
            if ($current === null) {
                // Missing or empty transport value — do not finish any rows.
                return 'skipped_unknown_current_device';
            }

            // Only exclude a UUID that identifies an *active* device session for this user.
            // Stale, invalid, or foreign-user UUIDs must not finish every row (including current).
            $ownsActive = DB::table('device_sessions')
                ->where('user_id', $user->id)
                ->where('uuid', $current)
                ->whereNull('finished_at')
                ->exists();

            if (! $ownsActive) {
                return 'skipped_unknown_current_device';
            }

            $q->where('uuid', '!=', $current);
        }

        try {
            $now = now();
            $q->update([
                'finished_at' => $now,
                'status' => 'finished',
                'last_activity_at' => $now,
            ]);

            return 'ok';
        } catch (\Throwable $e) {
            // Log exception class only — no query bindings or secrets.
            Log::warning('DeviceTracker finish update failed', ['exception' => $e::class]);

            return 'failed';
        }
    }

    /**
     * Read the DeviceTracker session id from the configured transport parameter only.
     */
    protected function resolveCurrentDeviceSessionUuid(?Request $request): ?string
    {
        if ($request === null) {
            return null;
        }

        $param = (string) config('devices.transports.session_id.parameter', 'laravel_session_id');
        $current = $request->cookie($param) ?? $request->header($param) ?? null;

        if (! is_string($current) || $current === '') {
            return null;
        }

        return $current;
    }
}
