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
 * Workflow (approved R13 handoff):
 * 1) Account holder initiates from their browser (public, non-enumerating).
 *    The initiating session retains an initiator token; only a hash is stored.
 * 2) School-scoped admin verifies identity offline and approves/rejects.
 *    Approval changes state only — administrators never receive or retrieve a
 *    redemption credential.
 * 3) After approval, only the initiating holder (token + optional session binding)
 *    can redeem and set a permanent password.
 * 4) Redemption is single-use; sessions/tokens are revoked; MFA is preserved.
 *
 * PRODUCT DECISION (dual approval): requiresDualApproval() currently treats
 * Laratrust super-admin / school admin as privileged. This is provisional —
 * Authorization domain has not published an authoritative privilege catalogue.
 * See PasswordRecoveryRequest::requiresDualApproval() and the delivery report.
 */
class OfflinePasswordRecoveryService
{
    public const GENERIC_INITIATE_MESSAGE = 'If an eligible account exists, a recovery request was recorded for school review.';

    public const INITIATOR_SESSION_KEY = 'auth.offline_recovery_initiator';

    public const PENDING_TTL_HOURS = 72;

    public const APPROVED_TTL_HOURS = 24;

    public function __construct(
        protected SessionRevocationService $revocation,
        protected UserAccountService $accounts,
    ) {
    }

    /**
     * Public initiation. Always returns the same message shape.
     * When a request is created, initiator_token_plain is returned once for the
     * caller to place in the initiating session — never shown to administrators.
     *
     * @return array{message: string, request_id: ?string, initiator_token_plain: ?string}
     */
    public function initiate(?User $account, School $school): array
    {
        $message = self::GENERIC_INITIATE_MESSAGE;

        if ($account === null || ! $account->canAuthenticate()) {
            return ['message' => $message, 'request_id' => null, 'initiator_token_plain' => null];
        }

        if (! $account->schools()->where('schools.id', $school->id)->exists()) {
            return ['message' => $message, 'request_id' => null, 'initiator_token_plain' => null];
        }

        return DB::transaction(function () use ($account, $school, $message) {
            $this->expireStaleRequests($account->id, $school->id);

            $existing = PasswordRecoveryRequest::query()
                ->where('user_id', $account->id)
                ->where('school_id', $school->id)
                ->whereIn('status', [
                    PasswordRecoveryRequest::STATUS_PENDING,
                    PasswordRecoveryRequest::STATUS_APPROVED,
                ])
                ->lockForUpdate()
                ->first();

            // Concurrency-safe: one active request per account+school.
            if ($existing) {
                return ['message' => $message, 'request_id' => $existing->id, 'initiator_token_plain' => null];
            }

            $plain = Str::random(64);

            $request = PasswordRecoveryRequest::query()->create([
                'user_id' => $account->id,
                'school_id' => $school->id,
                'status' => PasswordRecoveryRequest::STATUS_PENDING,
                'initiated_at' => now(),
                'expires_at' => now()->addHours(self::PENDING_TTL_HOURS),
                'initiator_token_hash' => Hash::make($plain),
                'approval_count' => 0,
            ]);

            return [
                'message' => $message,
                'request_id' => $request->id,
                'initiator_token_plain' => $plain,
            ];
        });
    }

    /**
     * School-scoped approval. Never returns a redemption credential.
     *
     * @return array{request: PasswordRecoveryRequest, fully_approved: bool}
     */
    public function approve(PasswordRecoveryRequest $request, User $approver, ?string $verificationMethod = null, ?string $notes = null): array
    {
        return DB::transaction(function () use ($request, $approver, $verificationMethod, $notes) {
            $locked = PasswordRecoveryRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            $this->expireIfNeeded($locked);
            $locked->refresh();

            if ($locked->status === PasswordRecoveryRequest::STATUS_EXPIRED) {
                throw ValidationException::withMessages(['request' => 'This recovery request has expired.']);
            }

            if (! $locked->isPending() && ! $locked->isApproved()) {
                throw ValidationException::withMessages(['request' => 'This recovery request cannot be approved.']);
            }

            if ((string) $approver->id === (string) $locked->user_id) {
                throw ValidationException::withMessages(['request' => 'Self-approval is not permitted.']);
            }

            if ($locked->first_approver_id && (string) $locked->first_approver_id === (string) $approver->id) {
                throw ValidationException::withMessages(['request' => 'Duplicate approval by the same administrator is not permitted.']);
            }
            if ($locked->second_approver_id && (string) $locked->second_approver_id === (string) $approver->id) {
                throw ValidationException::withMessages(['request' => 'Duplicate approval by the same administrator is not permitted.']);
            }

            $needsDual = $locked->requiresDualApproval();

            if ($locked->approval_count === 0) {
                $locked->first_approver_id = $approver->id;
                $locked->first_approved_at = now();
                $locked->identity_verification_method = $verificationMethod;
                $locked->identity_verification_notes = $notes;
                $locked->approval_count = 1;
            } elseif ($needsDual && $locked->approval_count === 1) {
                $locked->second_approver_id = $approver->id;
                $locked->second_approved_at = now();
                $locked->approval_count = 2;
            } else {
                throw ValidationException::withMessages(['request' => 'No further approval is required.']);
            }

            $fully = ! $needsDual || $locked->approval_count >= 2;
            if ($fully) {
                $locked->status = PasswordRecoveryRequest::STATUS_APPROVED;
                $locked->expires_at = now()->addHours(self::APPROVED_TTL_HOURS);
            }

            $locked->save();

            return ['request' => $locked->fresh(), 'fully_approved' => $fully];
        });
    }

    public function reject(PasswordRecoveryRequest $request, User $rejector, ?string $reason = null): PasswordRecoveryRequest
    {
        return DB::transaction(function () use ($request, $rejector, $reason) {
            $locked = PasswordRecoveryRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isPending() && ! $locked->isApproved()) {
                throw ValidationException::withMessages(['request' => 'This recovery request cannot be rejected.']);
            }

            if ((string) $rejector->id === (string) $locked->user_id) {
                throw ValidationException::withMessages(['request' => 'Self-rejection is not permitted.']);
            }

            $locked->status = PasswordRecoveryRequest::STATUS_REJECTED;
            $locked->rejected_by_id = $rejector->id;
            $locked->rejected_at = now();
            $locked->rejection_reason = $reason;
            $locked->save();

            return $locked->fresh();
        });
    }

    /**
     * Holder redeems with the initiator token retained from initiation.
     * Administrators never possess this token.
     */
    public function redeem(string $initiatorToken, string $newPassword): User
    {
        return DB::transaction(function () use ($initiatorToken, $newPassword) {
            $candidates = PasswordRecoveryRequest::query()
                ->where('status', PasswordRecoveryRequest::STATUS_APPROVED)
                ->where(function ($q) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->lockForUpdate()
                ->get();

            $match = null;
            foreach ($candidates as $candidate) {
                if ($candidate->initiator_token_hash && Hash::check($initiatorToken, $candidate->initiator_token_hash)) {
                    $match = $candidate;
                    break;
                }
            }

            if ($match === null) {
                throw ValidationException::withMessages([
                    'capability' => 'Invalid or expired recovery credential.',
                ]);
            }

            $user = User::query()->whereKey($match->user_id)->lockForUpdate()->firstOrFail();

            if (! $user->canAuthenticate()) {
                throw ValidationException::withMessages(['capability' => 'Account is not eligible to recover.']);
            }

            $user->forceFill([
                'password' => $newPassword,
                'force_password_change' => false,
            ])->save();

            $this->accounts->setForcePasswordChange($user->fresh(), false);

            $match->status = PasswordRecoveryRequest::STATUS_REDEEMED;
            $match->redeemed_at = now();
            $match->initiator_token_hash = null; // consume
            $match->sessions_revoked_at = now();
            $match->save();

            // Revoke all prior sessions/tokens — holder must sign in with new password.
            $this->revocation->revokeAllSessionsAndTokens($user);

            Log::info('Offline recovery redeemed', [
                'request_id' => $match->id,
                'user_id' => $user->id,
            ]);

            return $user->fresh();
        });
    }

    public function expireStaleRequests(?string $userId = null, ?string $schoolId = null): int
    {
        $q = PasswordRecoveryRequest::query()
            ->whereIn('status', [
                PasswordRecoveryRequest::STATUS_PENDING,
                PasswordRecoveryRequest::STATUS_APPROVED,
            ])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now());

        if ($userId) {
            $q->where('user_id', $userId);
        }
        if ($schoolId) {
            $q->where('school_id', $schoolId);
        }

        return $q->update(['status' => PasswordRecoveryRequest::STATUS_EXPIRED]);
    }

    protected function expireIfNeeded(PasswordRecoveryRequest $request): void
    {
        if ($request->expires_at && $request->expires_at->isPast()
            && in_array($request->status, [
                PasswordRecoveryRequest::STATUS_PENDING,
                PasswordRecoveryRequest::STATUS_APPROVED,
            ], true)
        ) {
            $request->status = PasswordRecoveryRequest::STATUS_EXPIRED;
            $request->save();
        }
    }
}
