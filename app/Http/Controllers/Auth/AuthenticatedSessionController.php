<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Session login/logout. Authentication is independent of school membership and roles.
 * Workspace/school selection is a subsequent concern after a valid session exists.
 */
class AuthenticatedSessionController extends Controller
{
    public function create(Request $request): InertiaResponse|JsonResponse|RedirectResponse
    {
        try {
            if ($request->user()) {
                return redirect()->intended(route('dashboard', absolute: false));
            }

            $school = function_exists('GetSchoolModel') ? GetSchoolModel() : null;
            $authSettings = function_exists('getMergedSettings')
                ? getMergedSettings('authentication', $school)
                : [];

            // Public registration is disabled in Phase 1 regardless of settings.
            $canRegister = false;

            // Usable school list for offline recovery (name selection — never raw UUIDs in the UI).
            // Membership is still verified server-side on initiate; this is only identification UX.
            $schools = $this->schoolsForOfflineRecoverySelection();

            if ($request->expectsJson()) {
                return response()->json([
                    'canResetPassword' => ($authSettings['allow_password_reset'] ?? true) && Route::has('password.request'),
                    'canRegister' => $canRegister,
                    'status' => session('status'),
                    'schools' => $schools,
                ]);
            }

            return Inertia::render('Auth/Login', [
                'canResetPassword' => ($authSettings['allow_password_reset'] ?? true) && Route::has('password.request'),
                'canRegister' => $canRegister,
                'status' => session('status'),
                'schools' => $schools,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to show login: '.$e->getMessage());

            return $this->respondWithError($request, 'Failed to load login page.');
        }
    }

    public function store(LoginRequest $request): RedirectResponse|JsonResponse
    {
        try {
            $request->authenticate();

            // Session fixation protection
            $request->session()->regenerate();
            // New session must re-confirm MFA
            $request->session()->forget('auth.2fa_confirmed_at');
            \App\Http\Controllers\Auth\ForcedPasswordChangeController::clearProofs($request);
            $request->session()->forget('auth.force_change_email_otp_at');

            $user = Auth::user();

            activity()
                ->performedOn($user)
                ->causedBy($user)
                ->withProperties([
                    'school_id' => function_exists('GetSchoolModel') ? GetSchoolModel()?->id : null,
                    'force_password_change' => $user->requiresPasswordChange(),
                ])
                ->log('User logged in');

            // Approved sequence: password auth → MFA (when enabled) → forced password change.
            // Never enter password.force.* before MFA is satisfied for MFA-enabled accounts.
            if (method_exists($user, 'hasTwoFactorEnabled') && $user->hasTwoFactorEnabled()) {
                if ($request->expectsJson()) {
                    return response()->json([
                        'message' => 'Two-factor authentication required.',
                        'two_factor_required' => true,
                        'force_password_change' => $user->requiresPasswordChange(),
                        'redirect' => route('2fa.challenge'),
                    ], 200);
                }

                return redirect()->route('2fa.challenge');
            }

            if ($user->requiresPasswordChange()) {
                if ($request->expectsJson()) {
                    return response()->json([
                        'message' => 'Password change required before continuing.',
                        'force_password_change' => true,
                        'redirect' => route('password.force.edit'),
                    ], 200);
                }

                return redirect()->route('password.force.edit');
            }

            // Optionally seed active school from membership if none is selected yet.
            // This is workspace convenience only — never a gate on authentication.
            $school = function_exists('GetSchoolModel') ? GetSchoolModel() : null;
            if ($school === null) {
                $first = $user->schools()->first();
                if ($first) {
                    app('schoolManager')->setActiveSchool($first);
                    session(['active_school_id' => $first->id]);
                }
            }

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Login successful.',
                    'user' => [
                        'id' => $user->id,
                        'username' => $user->username,
                        'full_name' => $user->full_name,
                    ],
                ]);
            }

            return redirect()->intended(route('dashboard', absolute: false));
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Login failed: '.$e->getMessage());
            Auth::logout();

            return $this->respondWithError($request, $e->getMessage());
        }
    }

    public function destroy(Request $request): RedirectResponse|JsonResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Logged out.']);
        }

        return redirect('/');
    }

    /**
     * Schools offered for offline recovery identification (display name → id).
     * Ready/Active only when the lifecycle column exists; otherwise name-ordered list.
     * Authorization and membership checks remain on the recovery initiate path.
     *
     * @return list<array{id: string, name: string}>
     */
    protected function schoolsForOfflineRecoverySelection(): array
    {
        try {
            $query = \App\Models\School::query()->orderBy('name');
            $probe = new \App\Models\School;
            if ($probe->hasStateColumn()) {
                $query->whereIn('state', [
                    \App\States\School\Ready::$name,
                    \App\States\School\Active::$name,
                ]);
            }

            return $query->get(['id', 'name'])
                ->map(static fn ($s) => [
                    'id' => (string) $s->id,
                    'name' => (string) $s->name,
                ])
                ->values()
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    protected function respondWithError(Request $request, string $message, int $status = 422): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message], $status);
        }

        return redirect()->back()->withErrors(['login' => $message]);
    }
}
