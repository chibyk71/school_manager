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
 * - partial: mix of success and failure among required mechanisms
 * - failed: every attempted required mechanism failed
 * - incomplete_unsupported: a required authentication store cannot be revoked with
 *   the configured backend (e.g. file/cookie session driver). Must not be treated
 *   as successful cleanup for offline recovery.
 *
 * Laravel sessions are only deleted when session.driver is `database`, using
 * config('session.table') and config('session.connection').
 */
class SessionRevocationService
{
    public const OUTCOME_COMPLETE = 'complete';

    public const OUTCOME_PARTIAL = 'partial';

    public const OUTCOME_FAILED = 'failed';

    /** @deprecated Prefer OUTCOME_INCOMPLETE_UNSUPPORTED for recovery fail-closed. */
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
     * Offline recovery: revoke every server-side session and device record.
     *
     * @return array{outcome: string, details: array<string, string>}
     */
    public function revokeAllSessionsAndTokens(User $user, ?Request $request = null): array
    {
        return $this->run($user, preserveLaravelSessionId: null, finishAllDevices: true, request: $request);
    }

    /**
     * True when the outcome is acceptable for offline recovery completion.
     * Unsupported session backends are never acceptable for recovery.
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
                // Driver says database but table missing — required mechanism unavailable.
                $hasUnsupportedRequired = true;
                $details['laravel_sessions'] = 'table_absent:'.$sessionTable;
            }
        } else {
            // Non-enumerable session backends cannot revoke peer sessions.
            // This is a required capability gap for offline recovery.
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
                }
                // skipped_* is not counted as success for preserve-current flows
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
            // Peer Laravel sessions cannot be enumerated/revoked with this driver.
            if ($succeeded > 0 && $failed === 0) {
                return ['outcome' => self::OUTCOME_INCOMPLETE_UNSUPPORTED, 'details' => $details];
            }
            if ($failed > 0) {
                return ['outcome' => self::OUTCOME_PARTIAL, 'details' => $details];
            }

            return ['outcome' => self::OUTCOME_INCOMPLETE_UNSUPPORTED, 'details' => $details];
        }

        if ($requiredAttempts === 0) {
            // No session table, no sanctum, no device_sessions, but driver was database with missing table already handled.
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
     * @return string ok|skipped_unknown_current_device|failed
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
                return 'skipped_unknown_current_device';
            }
            $q->where('uuid', '!=', $current);
        }

        $now = now();
        $q->update([
            'finished_at' => $now,
            'status' => 'finished',
            'last_activity_at' => $now,
        ]);

        return 'ok';
    }
}
