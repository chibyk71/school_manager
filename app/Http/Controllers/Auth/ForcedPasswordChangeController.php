<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\SessionRevocationService;
use App\Services\UserManagement\UserAccountService;
use Ichtrojan\Otp\Otp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Restricted first-login / forced password-change flow.
 * Available without school membership or roles.
 *
 * Security:
 * - MFA-enabled accounts must complete a real MFA challenge first (login order +
 *   EnsureTwoFactorVerified). Proof for replacement is auth.force_change_mfa_proof_at,
 *   which is purpose-bound and never set by safe-device trust.
 * - Non-MFA accounts use a dedicated force-change email OTP (not ordinary email
 *   verification). Verified Person primary email is enough; auth_email_enabled is
 *   not required (verification ≠ login-identifier eligibility).
 * - After replacement: current session may continue; other sessions/tokens revoked
 *   where supported (SessionRevocationService).
 */
class ForcedPasswordChangeController extends Controller
{
    public const SESSION_MFA_PROOF = 'auth.force_change_mfa_proof_at';

    public const SESSION_EMAIL_OTP_PROOF = 'auth.force_change_email_otp_at';

    private const EMAIL_OTP_THROTTLE_PREFIX = 'force-pw-email-otp:';

    public function edit(Request $request): InertiaResponse|JsonResponse|RedirectResponse
    {
        $user = $request->user();
        if ($user === null) {
            return redirect()->route('login');
        }

        if (! $user->requiresPasswordChange()) {
            return redirect()->intended(route('dashboard', absolute: false));
        }

        if ($request->expectsJson()) {
            return response()->json([
                'force_password_change' => true,
                'username' => $user->username,
                'mfa_required' => method_exists($user, 'hasTwoFactorEnabled') && $user->hasTwoFactorEnabled(),
                'email_otp_required' => $this->needsEmailOtpProof($user),
                'has_mfa_proof' => $request->session()->has(self::SESSION_MFA_PROOF),
                'has_email_otp_proof' => $request->session()->has(self::SESSION_EMAIL_OTP_PROOF),
            ]);
        }

        return Inertia::render('Auth/ForcePasswordChange', [
            'username' => $user->username,
            'mfaRequired' => method_exists($user, 'hasTwoFactorEnabled') && $user->hasTwoFactorEnabled(),
            'emailOtpRequired' => $this->needsEmailOtpProof($user),
            'hasMfaProof' => $request->session()->has(self::SESSION_MFA_PROOF),
            'hasEmailOtpProof' => $request->session()->has(self::SESSION_EMAIL_OTP_PROOF),
        ]);
    }

    public function update(Request $request, UserAccountService $accounts, SessionRevocationService $revocation): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        if ($user === null) {
            throw ValidationException::withMessages(['password' => 'Unauthenticated.']);
        }

        if (! $user->requiresPasswordChange()) {
            return $request->expectsJson()
                ? response()->json(['message' => 'No password change required.'])
                : redirect()->intended(route('dashboard', absolute: false));
        }

        $this->ensureVerificationBeforePasswordChange($user, $request);

        $validated = $request->validate([
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user->forceFill([
            'password' => $validated['password'],
            'force_password_change' => false,
        ])->save();

        $accounts->setForcePasswordChange($user->fresh(), false);

        // Purpose-bound proofs are single-use for this replacement.
        $request->session()->forget(self::SESSION_MFA_PROOF);
        $request->session()->forget(self::SESSION_EMAIL_OTP_PROOF);

        // Preserve the restricted current session; revoke other sessions/tokens.
        $request->session()->regenerate();
        $revocation->revokeOtherSessionsAndTokens($user, $request->session()->getId());

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Password updated.']);
        }

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Send a purpose-bound OTP to the Person primary email for forced password change.
     * Does not enable auth_email_enabled. Does not mark ordinary email verification.
     */
    public function sendEmailOtp(Request $request): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        if ($user === null || ! $user->requiresPasswordChange()) {
            throw ValidationException::withMessages(['otp' => 'Forced password change is not required.']);
        }

        if (method_exists($user, 'hasTwoFactorEnabled') && $user->hasTwoFactorEnabled()) {
            throw ValidationException::withMessages(['otp' => 'Use MFA challenge for this account.']);
        }

        $email = $user->profile?->email;
        if (! filled($email)) {
            throw ValidationException::withMessages(['otp' => 'No primary email on the linked person.']);
        }

        // Verified Person email required; login-identifier enablement is independent.
        if ($user->auth_email_verified_at === null) {
            throw ValidationException::withMessages([
                'otp' => 'Primary email must be verified before it can be used for this operation.',
            ]);
        }

        $throttleKey = self::EMAIL_OTP_THROTTLE_PREFIX.'send:'.$user->id;
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            throw ValidationException::withMessages([
                'otp' => "Too many OTP requests. Try again in {$seconds} seconds.",
            ]);
        }

        RateLimiter::hit($throttleKey, 60 * 15);

        // Resend invalidates prior unused codes for this identifier (OTP package semantics).
        $otp = app(Otp::class)->generate(strtolower($email), 'numeric', 6, 10);

        try {
            Notification::route('mail', $email)->notify(
                new \App\Notifications\ForcePasswordChangeOtpNotification((string) $otp->token)
            );
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Force-change email OTP delivery failed: '.$e->getMessage());
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'If eligible, a verification code has been sent.']);
        }

        return back()->with('status', 'If eligible, a verification code has been sent.');
    }

    /**
     * Validate force-change email OTP and set purpose-bound session proof.
     */
    public function verifyEmailOtp(Request $request): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        if ($user === null || ! $user->requiresPasswordChange()) {
            throw ValidationException::withMessages(['otp' => 'Forced password change is not required.']);
        }

        if (method_exists($user, 'hasTwoFactorEnabled') && $user->hasTwoFactorEnabled()) {
            throw ValidationException::withMessages(['otp' => 'Use MFA challenge for this account.']);
        }

        $email = $user->profile?->email;
        if (! filled($email) || $user->auth_email_verified_at === null) {
            throw ValidationException::withMessages(['otp' => 'Primary email is not eligible for this operation.']);
        }

        $throttleKey = self::EMAIL_OTP_THROTTLE_PREFIX.'verify:'.$user->id;
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            throw ValidationException::withMessages([
                'otp' => "Too many verification attempts. Try again in {$seconds} seconds.",
            ]);
        }

        $validated = $request->validate([
            'otp' => ['required', 'string', 'size:6'],
        ]);

        $response = app(Otp::class)->validate(strtolower($email), $validated['otp']);
        if (! $response->status) {
            RateLimiter::hit($throttleKey, 60 * 15);
            throw ValidationException::withMessages(['otp' => 'Invalid or expired code.']);
        }

        RateLimiter::clear($throttleKey);
        $request->session()->put(self::SESSION_EMAIL_OTP_PROOF, time());

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Email verified for password change.']);
        }

        return back()->with('status', 'Email verified for password change.');
    }

    /**
     * @throws ValidationException
     */
    protected function ensureVerificationBeforePasswordChange(User $user, Request $request): void
    {
        // Case 1: MFA enabled — require purpose-bound force-change MFA proof.
        // auth.2fa_confirmed_at (including from safe-device) is NOT sufficient.
        if (method_exists($user, 'hasTwoFactorEnabled') && $user->hasTwoFactorEnabled()) {
            if (! $request->session()->has(self::SESSION_MFA_PROOF)) {
                $msg = 'Two-factor authentication must be completed before changing your password.';
                throw ValidationException::withMessages([
                    $request->expectsJson() ? 'verification' : 'password' => $msg,
                ]);
            }

            return;
        }

        // Case 2: No MFA — verified Person primary email + purpose-bound OTP proof.
        // auth_email_enabled is intentionally not required.
        if ($user->auth_email_verified_at !== null && filled($user->profile?->email)) {
            if ($request->session()->has(self::SESSION_EMAIL_OTP_PROOF)) {
                return;
            }
            $msg = 'Please verify your email with the one-time code before changing your password.';
            throw ValidationException::withMessages([
                $request->expectsJson() ? 'verification' : 'password' => $msg,
            ]);
        }

        $msg = 'No eligible verification method available. Cannot change password.';
        throw ValidationException::withMessages([
            $request->expectsJson() ? 'verification' : 'password' => $msg,
        ]);
    }

    protected function needsEmailOtpProof(User $user): bool
    {
        if (method_exists($user, 'hasTwoFactorEnabled') && $user->hasTwoFactorEnabled()) {
            return false;
        }

        return $user->auth_email_verified_at !== null && filled($user->profile?->email);
    }
}
