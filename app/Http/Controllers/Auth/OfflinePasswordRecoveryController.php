<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Auth\PasswordRecoveryRequest;
use App\Models\School;
use App\Models\User;
use App\Services\Auth\OfflinePasswordRecoveryService;
use App\Support\Auth\AuthenticationEmail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Offline identity-verified recovery HTTP endpoints.
 * Public initiation is non-enumerating. Approval is school-scoped and authorized.
 */
class OfflinePasswordRecoveryController extends Controller
{
    public function __construct(protected OfflinePasswordRecoveryService $recovery)
    {
    }

    /**
     * Public initiation. Identifier may be username or email; response is always generic.
     */
    public function initiate(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'login' => ['required', 'string'],
            'school_id' => ['required', 'exists:schools,id'],
        ]);

        $school = School::query()->findOrFail($validated['school_id']);
        $login = trim($validated['login']);

        $account = User::query()->whereRaw('LOWER(username) = ?', [strtolower($login)])->first();
        if ($account === null && filter_var($login, FILTER_VALIDATE_EMAIL)) {
            $account = AuthenticationEmail::resolveEligibleAccount(strtolower($login));
            // Offline recovery may also match by Person email without auth-email login eligibility,
            // but public response stays generic. Prefer username or known eligible account.
            if ($account === null) {
                $account = User::query()
                    ->whereHas('profile', fn ($q) => $q->whereRaw('LOWER(email) = ?', [strtolower($login)]))
                    ->first();
            }
        }

        $result = $this->recovery->initiate($account, $school);

        if ($request->expectsJson()) {
            return response()->json(['message' => $result['message']]);
        }

        return back()->with('status', $result['message']);
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $school = function_exists('GetSchoolModel') ? GetSchoolModel() : null;
        if ($school === null) {
            abort(403, 'School context required.');
        }

        $this->authorizeSchoolAdmin($user, $school);

        $items = PasswordRecoveryRequest::query()
            ->where('school_id', $school->id)
            ->with(['user.profile'])
            ->latest('initiated_at')
            ->limit(100)
            ->get();

        return Inertia::render('Auth/OfflineRecovery/Index', [
            'requests' => $items,
            'school_id' => $school->id,
        ]);
    }

    public function approve(Request $request, PasswordRecoveryRequest $passwordRecoveryRequest): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $school = $passwordRecoveryRequest->school;
        $this->authorizeSchoolAdmin($user, $school);

        $result = $this->recovery->approve($passwordRecoveryRequest, $user);

        // Capability plain is returned once for private offline handoff — never persisted.
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $result['capability_plain']
                    ? 'Recovery approved. Deliver the capability privately to the account holder.'
                    : 'Approval recorded. Additional approval required for this account.',
                'capability' => $result['capability_plain'],
                'status' => $result['request']->status,
                'approval_count' => $result['request']->approval_count,
            ]);
        }

        return back()
            ->with('success', $result['capability_plain'] ? 'Recovery approved.' : 'Approval recorded.')
            ->with('recovery_capability', $result['capability_plain']);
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
            'capability' => ['required', 'string'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $this->recovery->redeem($validated['capability'], $validated['password']);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Password updated. You may sign in.']);
        }

        return redirect()->route('login')->with('status', 'Password updated. You may sign in.');
    }

    protected function authorizeSchoolAdmin(?User $user, School $school): void
    {
        if ($user === null) {
            abort(403);
        }

        if (method_exists($user, 'hasRole') && $user->hasRole('super-admin')) {
            return;
        }

        if (method_exists($user, 'hasRole') && $user->hasRole('admin', $school)) {
            return;
        }

        // Fallback: membership + explicit permission if Laratrust roles unavailable in tests.
        if ($user->schools()->where('schools.id', $school->id)->exists()
            && method_exists($user, 'isAbleTo')
            && $user->isAbleTo('password-recovery.approve')) {
            return;
        }

        abort(403, 'Not authorized to manage recovery for this school.');
    }
}
