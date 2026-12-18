<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\UserManagement\UserAccountService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Guest activation of Provisioned accounts via purpose-bound single-use credential.
 *
 * GET never consumes the token. POST consumes atomically with activation.
 * Does not mark email verified and does not authenticate the session.
 */
class AccountActivationController extends Controller
{
    private const MAX_ATTEMPTS = 8;

    private const DECAY_MINUTES = 30;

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
                ->route('login')
                ->withErrors(['email' => 'This activation link is invalid or has expired.']);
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

        try {
            $this->accounts->activateWithCredential(
                $validated['token'],
                $validated['password'],
            );
        } catch (ValidationException $e) {
            throw $e;
        }

        RateLimiter::clear($throttleKey);

        return redirect()
            ->route('login')
            ->with('status', 'Your account is active. Sign in with your username and the password you chose.');
    }

    protected function throttleKey(Request $request, string $token): string
    {
        $tokenFingerprint = substr(hash('sha256', $token), 0, 16);

        return 'account-activation:'.$tokenFingerprint.'|'.$request->ip();
    }
}
