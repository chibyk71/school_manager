<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Notifications\AccountCreatedNotification;
use App\Services\UserManagement\UserAccountService;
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
 * Guest activation of Provisioned accounts via purpose-bound single-use credential.
 *
 * GET never consumes the token. POST consumes atomically with activation.
 * Resend is non-enumerating and rate-limited.
 * Does not mark email verified and does not authenticate the session.
 */
class AccountActivationController extends Controller
{
    private const MAX_ATTEMPTS = 8;

    private const DECAY_MINUTES = 30;

    private const RESEND_MAX_ATTEMPTS = 5;

    private const RESEND_DECAY_MINUTES = 30;

    public function __construct(
        protected UserAccountService $accounts,
    ) {}

    /**
     * Show the activation form when the token is still usable.
     */
    public function create(Request $request, string $token): InertiaResponse|RedirectResponse
    {
        $credential = $this->accounts->findUsableActivationCredential($token);

        if ($credential === null) {
            return redirect()
                ->route('account.activate.resend.form')
                ->withErrors(['username' => 'This activation link is invalid or has expired. You can request a new link below.']);
        }

        $user = $credential->user;
        $username = $user?->username;

        return Inertia::render('Auth/ActivateAccount', [
            'token' => $token,
            'username' => $username,
        ]);
    }

    /**
     * Consume the credential and activate the account with the chosen password.
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $throttleKey = $this->throttleKey($request, $validated['token']);

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            throw ValidationException::withMessages([
                'token' => "Too many attempts. Please try again in {$seconds} seconds.",
            ]);
        }

        RateLimiter::hit($throttleKey, self::DECAY_MINUTES * 60);

        $this->accounts->activateWithCredential(
            $validated['token'],
            $validated['password'],
        );

        RateLimiter::clear($throttleKey);

        return redirect()
            ->route('login')
            ->with('status', 'Your account is active. Sign in with your username and the password you chose.');
    }

    /**
     * Show the guest resend form (request a new activation link by username).
     */
    public function resendForm(): InertiaResponse
    {
        return Inertia::render('Auth/ResendActivation');
    }

    /**
     * Request a new activation link.
     *
     * Always returns the same generic success status whether or not the account
     * exists, is provisioned, or has a delivery email (anti-enumeration).
     */
    public function resend(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'username' => ['required', 'string', 'max:255'],
        ]);

        $throttleKey = $this->resendThrottleKey($request, $validated['username']);

        if (RateLimiter::tooManyAttempts($throttleKey, self::RESEND_MAX_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            throw ValidationException::withMessages([
                'username' => "Too many attempts. Please try again in {$seconds} seconds.",
            ]);
        }

        RateLimiter::hit($throttleKey, self::RESEND_DECAY_MINUTES * 60);

        $prepared = $this->accounts->prepareActivationResend($validated['username']);

        if ($prepared !== null) {
            try {
                // Build URL only for delivery; do not log token or full URL.
                $activationUrl = url('/activate-account/'.$prepared['raw_token']);
                Notification::route('mail', $prepared['email'])
                    ->notify(new AccountCreatedNotification($prepared['user'], $activationUrl));
            } catch (\Throwable $e) {
                Log::warning('Activation resend notification failed', [
                    'exception' => $e::class,
                ]);
            }
        }

        return redirect()
            ->route('account.activate.resend.form')
            ->with('status', 'If an activatable account exists for that username, a new activation link has been sent.');
    }

    protected function throttleKey(Request $request, string $token): string
    {
        $tokenFingerprint = substr(hash('sha256', $token), 0, 16);

        return 'account-activation:'.$tokenFingerprint.'|'.$request->ip();
    }

    protected function resendThrottleKey(Request $request, string $username): string
    {
        $normalized = strtolower(trim($username));

        return 'account-activation-resend:'.$normalized.'|'.$request->ip();
    }
}
