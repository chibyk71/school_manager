<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\ForcePasswordChangeOtpNotification;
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
 * MFA proof (SESSION_MFA_PROOF) is a structured, purpose-bound payload:
 * - at: issued timestamp
 * - user_id: account binding
 * - purpose: always "force_password_change"
 * - TTL: MFA_PROOF_TTL_SECONDS
 * Only TwoFactorController::verify may issue it while requiresPasswordChange() is true.
 * Safe-device trust and generic auth.2fa_confirmed_at never satisfy this proof.
 */
class ForcedPasswordChangeController extends Controller
{
    public const SESSION_MFA_PROOF = 'auth.force_change_mfa_proof';

    public const SESSION_EMAIL_OTP_PROOF = 'auth.force_change_email_otp_proof';

    public const MFA_PROOF_TTL_SECONDS = 900;

    public const EMAIL_OTP_PROOF_TTL_SECONDS = 900;

    public const PURPOSE = 'force_password_change';

    private const EMAIL_OTP_THROTTLE_PREFIX = 'force-pw-email-otp:';

    public static function forceChangeOtpIdentifier(User $user, string $email): string
    {
        return 'force-change:'.$user->id.':'.strtolower(trim($email));
    }

    /**
     * Issue purpose-bound MFA proof after a successful TOTP/recovery challenge.
     */
    public static function issueMfaProof(Request $request, User $user): void
    {
        $request->session()->put(self::SESSION_MFA_PROOF, [
            'at' => time(),
            'user_id' => (string) $user->id,
            'purpose' => self::PURPOSE,
        ]);
    }

    /**
     * Session-level MFA proof validity for middleware (account + purpose + TTL).
     */
    public static function sessionHasValidMfaProof(Request $request, User $user): bool
    {
        $proof = $request->session()->get(self::SESSION_MFA_PROOF);
        if (! is_array($proof)) {
            return false;
        }
        if ((string) ($proof['user_id'] ?? '') !== (string) $user->id) {
            return false;
        }
        if (($proof['purpose'] ?? '') !== self::PURPOSE) {
            return false;
        }
        if (! $user->requiresPasswordChange()) {
            return false;
        }
        $at = (int) ($proof['at'] ?? 0);

        return $at > 0 && $at <= time() && (time() - $at) <= self::MFA_PROOF_TTL_SECONDS;
    }

    public static function clearProofs(Request $request): void
    {
        $request->session()->forget(self::SESSION_MFA_PROOF);
        $request->session()->forget(self::SESSION_EMAIL_OTP_PROOF);
        // Legacy scalar key from earlier R13 iterations
        $request->session()->forget('auth.force_change_mfa_proof_at');
        $request->session()->forget('auth.force_change_email_otp_at');
    }

    public function edit(Request $request): InertiaResponse|JsonResponse|RedirectResponse
    {
        $user = $request->user();
        if ($user === null) {
            return redirect()->route('login');
        }

        if (! $user->requiresPasswordChange()) {
            self::clearProofs($request);

            return redirect()->intended(route('dashboard', absolute: false));
        }

        $hasMfa = $this->hasValidMfaProof($user, $request);
        $hasEmail = $this->hasValidEmailOtpProof($user, $request);

        if ($request->expectsJson()) {
            return response()->json([
                'force_password_change' => true,
                'username' => $user->username,
                'mfa_required' => method_exists($user, 'hasTwoFactorEnabled') && $user->hasTwoFactorEnabled(),
                'email_otp_required' => $this->needsEmailOtpProof($user),
                'has_mfa_proof' => $hasMfa,
                'has_email_otp_proof' => $hasEmail,
            ]);
        }

        return Inertia::render('Auth/ForcePasswordChange', [
            'username' => $user->username,
            'mfaRequired' => method_exists($user, 'hasTwoFactorEnabled') && $user->hasTwoFactorEnabled(),
            'emailOtpRequired' => $this->needsEmailOtpProof($user),
            'hasMfaProof' => $hasMfa,
            'hasEmailOtpProof' => $hasEmail,
        ]);
    }

    public function update(Request $request, UserAccountService $accounts, SessionRevocationService $revocation): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        if ($user === null) {
            throw ValidationException::withMessages(['password' => 'Unauthenticated.']);
        }

        if (! $user->requiresPasswordChange()) {
            self::clearProofs($request);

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
        self::clearProofs($request);

        $request->session()->regenerate();
        $revocationOutcome = $revocation->revokeOtherSessionsAndTokens(
            $user,
            $request->session()->getId(),
            $request
        );
        // Mandatory replacement still completes; incomplete revocation is surfaced, not silent.
        if ($revocationOutcome['outcome'] !== SessionRevocationService::OUTCOME_COMPLETE) {
            \Illuminate\Support\Facades\Log::warning('Forced password change: other-session revocation incomplete', [
                'user_id' => $user->id,
                'outcome' => $revocationOutcome['outcome'],
                'details' => $revocationOutcome['details'],
            ]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Password updated.',
                'revocation_outcome' => $revocationOutcome['outcome'],
            ]);
        }

        $redirect = redirect()->intended(route('dashboard', absolute: false));
        if ($revocationOutcome['outcome'] !== SessionRevocationService::OUTCOME_COMPLETE) {
            $redirect = $redirect->with(
                'status',
                'Password updated. Other device sessions may still be active; sign out elsewhere if needed.'
            );
        }

        return $redirect;
    }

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

        $identifier = self::forceChangeOtpIdentifier($user, $email);
        $otp = app(Otp::class)->generate($identifier, 'numeric', 6, 10);

        try {
            Notification::route('mail', $email)->notify(
                new ForcePasswordChangeOtpNotification((string) $otp->token)
            );
        } catch (\Throwable $e) {
            Log::warning('Force-change email OTP delivery failed: '.$e->getMessage());
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'If eligible, a verification code has been sent.']);
        }

        return back()->with('status', 'If eligible, a verification code has been sent.');
    }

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

        $validated = $request->validate(['otp' => ['required', 'string', 'size:6']]);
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
            'purpose' => self::PURPOSE,
        ]);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Email verified for password change.']);
        }

        return back()->with('status', 'Email verified for password change.');
    }

    protected function ensureVerificationBeforePasswordChange(User $user, Request $request): void
    {
        if (method_exists($user, 'hasTwoFactorEnabled') && $user->hasTwoFactorEnabled()) {
            if (! $this->hasValidMfaProof($user, $request)) {
                throw ValidationException::withMessages([
                    $request->expectsJson() ? 'verification' : 'password' => 'Two-factor authentication must be completed before changing your password.',
                ]);
            }

            return;
        }

        if ($user->auth_email_verified_at !== null && filled($user->profile?->email)) {
            if ($this->hasValidEmailOtpProof($user, $request)) {
                return;
            }
            throw ValidationException::withMessages([
                $request->expectsJson() ? 'verification' : 'password' => 'Please verify your email with the one-time code before changing your password.',
            ]);
        }

        throw ValidationException::withMessages([
            $request->expectsJson() ? 'verification' : 'password' => 'No eligible verification method available. Cannot change password.',
        ]);
    }

    protected function hasValidMfaProof(User $user, Request $request): bool
    {
        $proof = $request->session()->get(self::SESSION_MFA_PROOF);
        if (! is_array($proof)) {
            return false;
        }
        if ((string) ($proof['user_id'] ?? '') !== (string) $user->id) {
            return false;
        }
        if (($proof['purpose'] ?? '') !== self::PURPOSE) {
            return false;
        }
        if (! $user->requiresPasswordChange()) {
            return false;
        }
        $at = (int) ($proof['at'] ?? 0);
        // Reject missing, non-positive, and future-dated proofs.
        if ($at <= 0 || $at > time() || (time() - $at) > self::MFA_PROOF_TTL_SECONDS) {
            return false;
        }

        return true;
    }

    protected function hasValidEmailOtpProof(User $user, Request $request): bool
    {
        $proof = $request->session()->get(self::SESSION_EMAIL_OTP_PROOF);
        if (! is_array($proof)) {
            return false;
        }
        if ((string) ($proof['user_id'] ?? '') !== (string) $user->id) {
            return false;
        }
        if (($proof['purpose'] ?? '') !== self::PURPOSE) {
            return false;
        }
        $email = strtolower(trim((string) ($user->profile?->email ?? '')));
        if ($email === '' || strtolower(trim((string) ($proof['email'] ?? ''))) !== $email) {
            return false;
        }
        if (! $user->requiresPasswordChange()) {
            return false;
        }
        $at = (int) ($proof['at'] ?? 0);
        if ($at <= 0 || $at > time() || (time() - $at) > self::EMAIL_OTP_PROOF_TTL_SECONDS) {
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
