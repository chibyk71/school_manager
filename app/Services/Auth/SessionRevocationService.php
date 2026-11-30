<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Revoke other sessions and API tokens after credential-changing operations.
 *
 * Supported mechanisms (best-effort, no general session-management module):
 * - Laravel database session driver: delete other rows in `sessions` for this user_id.
 * - Sanctum personal access tokens: delete tokens for the user when the table exists.
 * - DeviceTracker `device_sessions`: mark non-current rows finished when the table exists.
 *
 * Limitations: file/cookie session drivers cannot enumerate other server-side sessions;
 * those clients remain until natural expiry. Documented for operators — do not claim
 * full multi-device kill for non-database session stores.
 */
class SessionRevocationService
{
    /**
     * @param  string|null  $currentSessionId  Laravel session id to preserve (null = revoke all)
     */
    public function revokeOtherSessionsAndTokens(User $user, ?string $currentSessionId = null): void
    {
        $this->revokeLaravelSessions($user, $currentSessionId);
        $this->revokeSanctumTokens($user);
        $this->finishDeviceSessions($user);
    }

    /** Revoke every server-side session and token for the account (offline recovery). */
    public function revokeAllSessionsAndTokens(User $user): void
    {
        $this->revokeOtherSessionsAndTokens($user, null);
    }

    protected function revokeLaravelSessions(User $user, ?string $currentSessionId): void
    {
        if (! Schema::hasTable('sessions')) {
            return;
        }

        try {
            $q = DB::table('sessions')->where('user_id', $user->id);
            if ($currentSessionId !== null && $currentSessionId !== '') {
                $q->where('id', '!=', $currentSessionId);
            }
            $q->delete();
        } catch (\Throwable $e) {
            Log::warning('Session revocation (sessions table) failed: '.$e->getMessage());
        }
    }

    protected function revokeSanctumTokens(User $user): void
    {
        if (! Schema::hasTable('personal_access_tokens')) {
            return;
        }

        try {
            DB::table('personal_access_tokens')
                ->where('tokenable_type', User::class)
                ->where('tokenable_id', $user->id)
                ->delete();
        } catch (\Throwable $e) {
            Log::warning('Session revocation (Sanctum tokens) failed: '.$e->getMessage());
        }
    }

    protected function finishDeviceSessions(User $user): void
    {
        if (! Schema::hasTable('device_sessions')) {
            return;
        }

        try {
            $now = now();
            DB::table('device_sessions')
                ->where('user_id', $user->id)
                ->whereNull('finished_at')
                ->update([
                    'finished_at' => $now,
                    'status' => 'finished',
                    'last_activity_at' => $now,
                ]);
        } catch (\Throwable $e) {
            Log::warning('Session revocation (device_sessions) failed: '.$e->getMessage());
        }
    }
}
