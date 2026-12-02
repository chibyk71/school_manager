<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks unrestricted workspace access until MFA challenge succeeds for the session.
 *
 * Accounts without MFA enabled pass through. When MFA is enabled, access is allowed
 * only if the session has completed a real challenge (auth.2fa_confirmed_at) or —
 * when two-factor.safe_devices.enabled and force_password_change is false — the
 * request presents a valid safe device.
 *
 * Security invariants (forced password change):
 * - Safe-device trust MUST NOT skip the MFA challenge when requiresPasswordChange().
 * - Safe-device trust MUST NOT write auth.force_change_mfa_proof_at.
 * - That purpose-bound marker is set only by TwoFactorController::verify after a
 *   successful TOTP/recovery challenge while force_password_change is true.
 * - Forced-password routes are intentionally not exempt: MFA (when enabled) must
 *   complete before the restricted password-change screen is entered.
 */
class EnsureTwoFactorVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! method_exists($user, 'hasTwoFactorEnabled') || ! $user->hasTwoFactorEnabled()) {
            return $next($request);
        }

        $forcePending = method_exists($user, 'requiresPasswordChange') && $user->requiresPasswordChange();

        // While mandatory password replacement is pending, MFA management (enable/confirm/disable)
        // must not be reachable — only the challenge/verify path (and force-change after proof).
        if ($forcePending && $request->routeIs(['2fa.disable', '2fa.enable', '2fa.confirm'])) {
            return redirect()->route('2fa.challenge');
        }

        // Challenge and (when not force-pending) management routes remain reachable without a prior marker.
        if ($request->routeIs([
            '2fa.challenge',
            '2fa.verify',
            '2fa.enable',
            '2fa.confirm',
            '2fa.disable',
            'logout',
            // Restricted force-change OTP endpoints are only for non-MFA accounts;
            // MFA accounts reach force-change only after purpose-bound MFA proof.
            'password.force.edit',
            'password.force.update',
            'password.force.otp.send',
            'password.force.otp.verify',
        ])) {
            // Still require MFA proof before force-change edit/update when MFA is on.
            if ($forcePending && $request->routeIs(['password.force.edit', 'password.force.update'])) {
                if (! \App\Http\Controllers\Auth\ForcedPasswordChangeController::sessionHasValidMfaProof($request, $user)) {
                    return redirect()->route('2fa.challenge');
                }
            }

            return $next($request);
        }

        // Real challenge confirmation for this session (set by TwoFactorController::verify).
        if ($request->session()->get('auth.2fa_confirmed_at')) {
            return $next($request);
        }

        // Safe-device bypass is DISABLED while mandatory password replacement is pending.
        // The user must complete a fresh TOTP/recovery challenge even with a valid cookie.
        if (! $forcePending
            && (bool) config('two-factor.safe_devices.enabled', false)
            && method_exists($user, 'isSafeDevice')
            && $user->isSafeDevice($request)
        ) {
            $request->session()->put('auth.2fa_confirmed_at', time());

            return $next($request);
        }

        return redirect()->route('2fa.challenge');
    }
}
