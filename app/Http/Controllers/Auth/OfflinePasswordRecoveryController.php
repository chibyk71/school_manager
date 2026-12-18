<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Auth\PasswordRecoveryRequest;
use App\Models\Profile;
use App\Models\School;
use App\Models\User;
use App\Services\Auth\OfflinePasswordRecoveryService;
use App\Support\Auth\AuthenticationEmail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Offline identity-verified recovery HTTP endpoints.
 *
 * Public initiation is non-enumerating. The initiator token is stored only in the
 * initiating browser session — approval responses never include a redemption credential.
 */
class OfflinePasswordRecoveryController extends Controller
{
    public function __construct(protected OfflinePasswordRecoveryService $recovery) {}

    public function initiate(Request $request): JsonResponse|RedirectResponse
    {
        $throttleKey = 'offline-recovery-init:'.$request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, 6)) {
            throw ValidationException::withMessages([
                'login' => 'Too many recovery attempts. Please try again later.',
            ]);
        }
        RateLimiter::hit($throttleKey, 60);

        $validated = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'school_id' => ['required', 'uuid', 'exists:schools,id'],
        ]);

        $school = School::query()->findOrFail($validated['school_id']);
        $login = trim($validated['login']);

        // Offline recovery is identity-verified by the school, not email-login entitlement.
        // Resolve by username or by Person primary email (verified state not required here).
        $account = null;
        if (str_contains($login, '@')) {
            $normalized = AuthenticationEmail::normalize($login);
            $profile = Profile::query()
                ->whereRaw('LOWER(email) = ?', [$normalized])
                ->whereNotNull('user_id')
                ->whereNull('deleted_at')
                ->with('user')
                ->get();
            // Fail closed on shared emails.
            if ($profile->count() === 1) {
                $account = $profile->first()->user;
            }
        } else {
            $account = User::query()->where('username', $login)->first();
        }

        $result = $this->recovery->initiate($account instanceof User ? $account : null, $school);

        // Holder-only token stays in the initiating session; never in the admin path.
        if (! empty($result['initiator_token_plain'])) {
            $request->session()->put(OfflinePasswordRecoveryService::INITIATOR_SESSION_KEY, [
                'token' => $result['initiator_token_plain'],
                'request_id' => $result['request_id'],
                'at' => time(),
            ]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $result['message'],
                // Intentionally omit initiator_token and request_id from public JSON
                // to preserve non-enumeration; token is session-bound only.
            ]);
        }

        return back()->with('status', $result['message']);
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $schoolId = $request->query('school_id') ?? $request->header('X-School-Id');

        if (! $schoolId) {
            abort(422, 'school_id is required.');
        }

        $school = School::query()->findOrFail($schoolId);
        $this->authorizeSchoolAdmin($user, $school);

        $this->recovery->expireStaleRequests(schoolId: $school->id);

        $items = PasswordRecoveryRequest::query()
            ->where('school_id', $school->id)
            ->whereIn('status', [
                PasswordRecoveryRequest::STATUS_PENDING,
                PasswordRecoveryRequest::STATUS_APPROVED,
            ])
            ->with(['user:id,username', 'firstApprover:id,username'])
            ->orderByDesc('initiated_at')
            ->limit(100)
            ->get()
            ->makeHidden(['initiator_token_hash']);

        if ($request->expectsJson()) {
            return response()->json(['data' => $items]);
        }

        return Inertia::render('Auth/OfflineRecovery/Index', [
            'requests' => $items,
            'schoolId' => $school->id,
        ]);
    }

    public function approve(Request $request, PasswordRecoveryRequest $passwordRecoveryRequest): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $this->authorizeSchoolAdmin($user, $passwordRecoveryRequest->school);

        $throttleKey = 'offline-recovery-approve:'.$user->id;
        if (RateLimiter::tooManyAttempts($throttleKey, 20)) {
            throw ValidationException::withMessages(['request' => 'Too many approval attempts.']);
        }
        RateLimiter::hit($throttleKey, 60);

        $validated = $request->validate([
            'identity_verification_method' => ['required', 'string', 'max:64'],
            'identity_verification_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $result = $this->recovery->approve(
            $passwordRecoveryRequest,
            $user,
            $validated['identity_verification_method'],
            $validated['identity_verification_notes'] ?? null,
        );

        // NEVER include a recovery capability or initiator token in the admin response.
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $result['fully_approved']
                    ? 'Recovery request approved. The account holder may complete redemption.'
                    : 'Approval recorded; additional approval required.',
                'status' => $result['request']->status,
                'approval_count' => $result['request']->approval_count,
            ]);
        }

        return back()->with('success', $result['fully_approved']
            ? 'Recovery request approved.'
            : 'Approval recorded; additional approval required.');
    }

    public function reject(Request $request, PasswordRecoveryRequest $passwordRecoveryRequest): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $this->authorizeSchoolAdmin($user, $passwordRecoveryRequest->school);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->recovery->reject($passwordRecoveryRequest, $user, $validated['reason'] ?? null);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Recovery request rejected.']);
        }

        return back()->with('success', 'Recovery request rejected.');
    }

    public function redeemForm(Request $request)
    {
        return Inertia::render('Auth/OfflineRecovery/Redeem');
    }

    public function redeem(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        // Redemption is bound to the initiating browser session only.
        // A manually posted capability is intentionally not accepted.
        $sessionBag = $request->session()->get(OfflinePasswordRecoveryService::INITIATOR_SESSION_KEY);
        if (! is_array($sessionBag)) {
            throw ValidationException::withMessages([
                'password' => 'Recovery must be completed from the original initiating browser session.',
            ]);
        }

        $this->recovery->redeemFromInitiatorSession($sessionBag, $validated['password'], $request);

        $request->session()->forget(OfflinePasswordRecoveryService::INITIATOR_SESSION_KEY);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Password updated. You may sign in.']);
        }

        return redirect()->route('login')->with('status', 'Password updated. You may sign in.');
    }

    /**
     * Approval must be authorized for the recovery request's school specifically.
     * Membership alone is insufficient. Global permission without school scope is insufficient.
     * Super-admin follows existing project convention (platform-wide).
     */
    /**
     * School-scoped authorization only. Global super-admin override is intentionally
     * not applied here — recovery must be authorized for the request's school.
     * Requires membership in the school plus admin role or an explicit
     * password-recovery.approve permission scoped to that school.
     */
    protected function authorizeSchoolAdmin(?User $user, School $school): void
    {
        if ($user === null) {
            abort(403);
        }

        // Must belong to the school (explicit membership).
        $belongs = $user->schools()->where('schools.id', $school->id)->exists();
        if (! $belongs) {
            abort(403, 'Not authorized to manage recovery for this school.');
        }

        // School-scoped admin role for THIS school.
        if (method_exists($user, 'hasRole') && $user->hasRole('admin', $school)) {
            return;
        }

        // Explicit school-scoped permission when available.
        if (method_exists($user, 'isAbleTo')) {
            try {
                if ($user->isAbleTo('password-recovery.approve', $school)) {
                    return;
                }
            } catch (\Throwable) {
                // Fall through — do not grant on exception.
            }
        }

        abort(403, 'Not authorized to manage recovery for this school.');
    }
}
