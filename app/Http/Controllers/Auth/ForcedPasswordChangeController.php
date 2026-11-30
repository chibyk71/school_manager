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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Restricted first-login / forced password-change flow.
 *
 * Security:
 * - MFA-enabled accounts must complete a real MFA challenge first. Proof for
 *   replacement is auth.force_change_mfa_proof_at (never set by safe-device trust).
 * - Non-MFA accounts use a dedicated force-change email OTP under a distinct
 *   identifier namespace (force-change:{userId}:{email}). Ordinary email verification
 *   and password-reset OTPs cannot satisfy this namespace (and vice versa).
 * - Verified Person primary email is enough; auth_email_enabled is not required.
 * - Email OTP proof is account-bound, email-bound, and time-bound (TTL).
 * - After replacement: current session may continue; other sessions/tokens revoked.
 */
class ForcedPasswordChangeController extends Controller
{
    public const SESSION_MFA_PROOF = 'auth.force_change_mfa_proof_at';

    /** Session key for purpose-bound email-OTP proof payload (array: at, user_id, email). */
    public const SESSION_EMAIL_OTP_PROOF = 'auth.force_change_email_otp_proof';

    /** Proof lifetime in seconds. */
    public const EMAIL_OTP_PROOF_TTL_SECONDS = 900;

    private const EMAIL_OTP_THROTTLE_PREFIX = 'force-pw-email-otp:';

    /**
     * Distinct OTP identifier so force-change codes cannot satisfy ordinary
     * email verification or password-reset checks (and vice versa).
     */
    public static function forceChangeOtpIdentifier(User $user, string $email): string
    {
        return 'force-change:'.$user->id.':'.strtolower(trim($email));
    }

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
                'has_email_otp_proof' => $this->hasValidEmailOtpProof($user, $request),
            ]);
        }

        return Inertia::render('Auth/ForcePasswordChange', [
            'username' => $user->username,
            'mfaRequired' => method_exists($user, 'hasTwoFactorEnabled') && $user->hasTwoFactorEnabled(),
            'emailOtpRequired' => $this->needsEmailOtpProof($user),
            'hasMfaProof' => $request->session()->has(self::SESSION_MFA_PROOF),
            'hasEmailOtpProof' => $this->hasValidEmailOtpProof($user, $request),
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

        $request->session()->forget(self::SESSION_MFA_PROOF);
        $request->session()->forget(self::SESSION_EMAIL_OTP_PROOF);

        // Preserve restricted current session; revoke other sessions/tokens where supported.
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

        // Purpose-bound identifier; generating again invalidates prior unused codes.
        $identifier = self::forceChangeOtpIdentifier($user, $email);
        $otp = app(Otp::class)->generate($identifier, 'numeric', 6, 10);

        try {
            Notification::route('mail', $email)->notify(
                new \App\Notifications\ForcePasswordChangeOtpNotification((string) $otp->token)
            );
        } catch (\Throwable $e) {
            Log::warning('Force-change email OTP delivery failed: '.$e->getMessage());
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'If eligible, a verification code has been sent.']);
        }

        return back()->with('status', 'If eligible, a verification code has been sent.');
    }

    /**
     * Validate force-change email OTP and set purpose-bound, time-bound session proof.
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

        $identifier = self::forceChangeOtpIdentifier($user, $email);
        $check = app(Otp::class)->validate($identifier, $validated['otp']);

        if (! ($check->status ?? false)) {
            RateLimiter::hit($throttleKey, 60 * 15);
            throw ValidationException::withMessages(['otp' => 'Invalid or expired verification code.']);
        }

        RateLimiter::clear($throttleKey);

        $request->session()->put(self::SESSION_EMAIL_OTP_PROOF, [
            'at' => time(),
            'user_id' => (string) $user->id,
            'email' => strtolower(trim($email)),
        ]);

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
        // Case 1: MFA enabled — purpose-bound force-change MFA proof only.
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
            if ($this->hasValidEmailOtpProof($user, $request)) {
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

    /**
     * Proof must be present, unexpired, and bound to the authenticated account + email.
     */
    protected function hasValidEmailOtpProof(User $user, Request $request): bool
    {
        $proof = $request->session()->get(self::SESSION_EMAIL_OTP_PROOF);
        if (! is_array($proof)) {
            return false;
        }
        if ((string) ($proof['user_id'] ?? '') !== (string) $user->id) {
            return false;
        }
        $email = strtolower(trim((string) ($user->profile?->email ?? '')));
        if ($email === '' || strtolower(trim((string) ($proof['email'] ?? ''))) !== $email) {
            return false;
        }
        $at = (int) ($proof['at'] ?? 0);
        if ($at <= 0 || (time() - $at) > self::EMAIL_OTP_PROOF_TTL_SECONDS) {
            return false;
        }

        return true;
    }

    protected function needsEmailOtpProof(User $user): bool
    {
        if (method_exists($user, 'hasTwoFactorEnabled') && $user->hasTwoFactorEnabled()) {
            return false;
        }

        return $user->auth_email_verified_at !== null && filled($user->profile?->email);
    }
}
