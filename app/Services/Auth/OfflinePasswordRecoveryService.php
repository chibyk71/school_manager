<?php

namespace App\Services\Auth;

use App\Models\Auth\PasswordRecoveryRequest;
use App\Models\School;
use App\Models\User;
use App\Services\UserManagement\UserAccountService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Offline identity-verified password recovery.
 *
 * Workflow:
 * 1) Account holder initiates (public, non-enumerating response).
 * 2) School-scoped admin verifies identity offline and approves/rejects.
 * 3) Ordinary targets: one approver. Privileged targets: two distinct approvers.
 * 4) After required approvals, a one-time capability is generated (returned once
 *    to the admin channel for private handoff — never stored in plain form).
 * 5) Holder redeems capability, sets permanent password; capability consumed;
 *    other sessions/tokens revoked; MFA preserved.
 *
 * Admins never create requests on behalf of users, never retrieve an existing
 * raw capability after issuance, and never set the permanent password for the user.
 */
class OfflinePasswordRecoveryService
{
    public const GENERIC_INITIATE_MESSAGE = 'If an eligible account exists, a recovery request was recorded for school review.';

    public function __construct(
        protected SessionRevocationService $revocation,
        protected UserAccountService $accounts,
    ) {
    }

    /**
     * Public initiation. Always returns the same message shape.
     *
     * @return array{message: string, request_id: ?string}
     */
    public function initiate(?User $account, School $school): array
    {
        $message = self::GENERIC_INITIATE_MESSAGE;

        if ($account === null || ! $account->canAuthenticate()) {
            return ['message' => $message, 'request_id' => null];
        }

        // Membership at the school is required so admins can process offline.
        if (! $account->schools()->where('schools.id', $school->id)->exists()) {
            return ['message' => $message, 'request_id' => null];
        }

        // One open pending request per account+school.
        $existing = PasswordRecoveryRequest::query()
            ->where('user_id', $account->id)
            ->where('school_id', $school->id)
            ->where('status', PasswordRecoveryRequest::STATUS_PENDING)
            ->first();

        if ($existing) {
            return ['message' => $message, 'request_id' => $existing->id];
        }

        $request = PasswordRecoveryRequest::query()->create([
            'user_id' => $account->id,
            'school_id' => $school->id,
            'status' => PasswordRecoveryRequest::STATUS_PENDING,
            'initiated_at' => now(),
            'approval_count' => 0,
        ]);

        return ['message' => $message, 'request_id' => $request->id];
    }

    /**
     * School-scoped approval. Self-approval is rejected.
     *
     * @return array{request: PasswordRecoveryRequest, capability_plain: ?string}
     */
    public function approve(PasswordRecoveryRequest $request, User $approver): array
    {
        return DB::transaction(function () use ($request, $approver) {
            /** @var PasswordRecoveryRequest $locked */
            $locked = PasswordRecoveryRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== PasswordRecoveryRequest::STATUS_PENDING
                && $locked->status !== PasswordRecoveryRequest::STATUS_APPROVED) {
                throw ValidationException::withMessages(['request' => 'This recovery request cannot be approved.']);
            }

            if ($locked->user_id === $approver->id) {
                throw ValidationException::withMessages(['request' => 'You cannot approve your own recovery request.']);
            }

            // Approver must belong to the school (school-scoped authorization).
            if (! $approver->schools()->where('schools.id', $locked->school_id)->exists()
                && ! (method_exists($approver, 'hasRole') && $approver->hasRole('super-admin'))) {
                throw ValidationException::withMessages(['request' => 'Approver is not authorized for this school.']);
            }

            $required = $locked->requiresDualApproval() ? 2 : 1;

            if ($locked->first_approver_id === $approver->id || $locked->second_approver_id === $approver->id) {
                throw ValidationException::withMessages(['request' => 'You have already approved this request.']);
            }

            if ($locked->first_approver_id === null) {
                $locked->first_approver_id = $approver->id;
                $locked->approval_count = 1;
            } elseif ($locked->second_approver_id === null) {
                $locked->second_approver_id = $approver->id;
                $locked->approval_count = 2;
            } else {
                throw ValidationException::withMessages(['request' => 'Approval quota already met.']);
            }

            $capabilityPlain = null;

            if ($locked->approval_count >= $required) {
                $capabilityPlain = Str::random(64);
                $locked->capability_hash = Hash::make($capabilityPlain);
                $locked->capability_expires_at = now()->addHours(24);
                $locked->status = PasswordRecoveryRequest::STATUS_APPROVED;
            }

            $locked->save();

            return [
                'request' => $locked->fresh(),
                // Returned once to the approving administrator for private offline handoff.
                'capability_plain' => $capabilityPlain,
            ];
        });
    }

    public function reject(PasswordRecoveryRequest $request, User $approver, ?string $reason = null): PasswordRecoveryRequest
    {
        return DB::transaction(function () use ($request, $approver, $reason) {
            /** @var PasswordRecoveryRequest $locked */
            $locked = PasswordRecoveryRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== PasswordRecoveryRequest::STATUS_PENDING) {
                throw ValidationException::withMessages(['request' => 'Only pending requests can be rejected.']);
            }

            if ($locked->user_id === $approver->id) {
                throw ValidationException::withMessages(['request' => 'You cannot reject your own recovery request.']);
            }

            $locked->forceFill([
                'status' => PasswordRecoveryRequest::STATUS_REJECTED,
                'rejection_reason' => $reason,
                'capability_hash' => null,
                'capability_expires_at' => null,
            ])->save();

            return $locked->fresh();
        });
    }

    /**
     * Redeem a one-time capability and set the permanent password.
     */
    public function redeem(string $capabilityPlain, string $newPassword): User
    {
        if (strlen($newPassword) < 8) {
            throw ValidationException::withMessages(['password' => 'Password must be at least 8 characters.']);
        }

        return DB::transaction(function () use ($capabilityPlain, $newPassword) {
            $candidates = PasswordRecoveryRequest::query()
                ->where('status', PasswordRecoveryRequest::STATUS_APPROVED)
                ->whereNotNull('capability_hash')
                ->where('capability_expires_at', '>', now())
                ->lockForUpdate()
                ->get();

            $match = null;
            foreach ($candidates as $candidate) {
                if (Hash::check($capabilityPlain, $candidate->capability_hash)) {
                    $match = $candidate;
                    break;
                }
            }

            if ($match === null) {
                throw ValidationException::withMessages(['capability' => 'Invalid or expired recovery capability.']);
            }

            /** @var User $user */
            $user = User::query()->whereKey($match->user_id)->lockForUpdate()->firstOrFail();

            $user->forceFill([
                'password' => $newPassword,
                'force_password_change' => false,
            ])->save();

            $match->forceFill([
                'status' => PasswordRecoveryRequest::STATUS_REDEEMED,
                'redeemed_at' => now(),
                'capability_hash' => null, // atomic consume — no replay
                'capability_expires_at' => null,
            ])->save();

            // MFA preserved by not touching two-factor columns.
            $this->revocation->revokeOtherSessionsAndTokens($user, null);

            return $user->fresh();
        });
    }
}
