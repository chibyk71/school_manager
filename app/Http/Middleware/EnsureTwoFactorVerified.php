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
 * when two-factor.safe_devices.enabled — the request presents a valid safe device.
 *
 * Security invariant (forced password change):
 * Safe-device trust may write auth.2fa_confirmed_at for ordinary workspace access.
 * It MUST NOT write or satisfy auth.force_change_mfa_proof_at. That dedicated,
 * purpose-bound marker is set only by TwoFactorController::verify after a successful
 * TOTP/recovery challenge while force_password_change is true.
 *
 * Forced-password routes are intentionally NOT exempt here: MFA (when enabled) must
 * complete before the restricted password-change screen is entered.
 */
class EnsureTwoFactorVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! method_exists($user, 'hasTwoFactorEnabled') || ! $user->hasTwoFactorEnabled()) {
            return $next($request);
        }

        // Real challenge confirmation for this session (set by TwoFactorController::verify only).
        if ($request->session()->get('auth.2fa_confirmed_at')) {
            return $next($request);
        }

        // Challenge and management routes must remain reachable without a prior marker.
        // Forced-password routes are deliberately excluded: user must complete MFA first.
        if ($request->routeIs([
            '2fa.challenge',
            '2fa.verify',
            '2fa.enable',
            '2fa.confirm',
            '2fa.disable',
            'logout',
        ])) {
            return $next($request);
        }

        // Safe-device bypass for ordinary workspace routes only.
        // Does NOT grant auth.force_change_mfa_proof_at (forced-change proof).
        if ((bool) config('two-factor.safe_devices.enabled', false)
            && method_exists($user, 'isSafeDevice')
            && $user->isSafeDevice($request)) {
            $request->session()->put('auth.2fa_confirmed_at', time());

            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Two-factor authentication required.',
                'two_factor_required' => true,
            ], 403);
        }

        return redirect()->route('2fa.challenge');
    }
}
