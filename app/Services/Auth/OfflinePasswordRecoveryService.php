<?php

namespace App\Services\Auth;

use App\Models\Auth\PasswordRecoveryRequest;
use App\Models\School;
use App\Models\User;
use App\Services\UserManagement\UserAccountService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Offline identity-verified password recovery.
 *
 * Handoff: initiator token is session-bound only. Administrators never receive it.
 * Redemption requires the initiating session bag (request_id + token), not a posted capability.
 *
 * Active uniqueness: partial unique index on (user_id, school_id) WHERE status IN (pending, approved)
 * plus transactional lockForUpdate. Query-level checks alone are not the guarantee.
 *
 * Dual approval: DISABLED until Authorization domain defines privileged accounts.
 * requiresDualApproval() always returns false; single school-scoped approval is sufficient.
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

        try {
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
        } catch (\Illuminate\Database\QueryException $e) {
            // Unique partial index collision under concurrency — treat as existing active request.
            Log::info('Offline recovery initiate uniqueness collision', ['message' => $e->getMessage()]);

            return ['message' => $message, 'request_id' => null, 'initiator_token_plain' => null];
        }
    }

    /**
     * @return array{request: PasswordRecoveryRequest, fully_approved: bool}
     */
    public function approve(
        PasswordRecoveryRequest $request,
        User $approver,
        ?string $verificationMethod = null,
        ?string $notes = null,
    ): array {
        return DB::transaction(function () use ($request, $approver, $verificationMethod, $notes) {
            $locked = PasswordRecoveryRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            $this->expireIfNeeded($locked);
            $locked->refresh();

            if ($locked->status === PasswordRecoveryRequest::STATUS_EXPIRED) {
                throw ValidationException::withMessages(['request' => 'This recovery request has expired.']);
            }
            if (! $locked->isPending()) {
                throw ValidationException::withMessages(['request' => 'This recovery request cannot be approved.']);
            }
            if ((string) $approver->id === (string) $locked->user_id) {
                throw ValidationException::withMessages(['request' => 'Self-approval is not permitted.']);
            }

            // Dual approval is intentionally disabled until product defines privileged accounts.
            // Single distinct school-scoped approver is required.
            if ($locked->approval_count === 0) {
                $locked->first_approver_id = $approver->id;
                $locked->first_approved_at = now();
                $locked->first_verification_method = $verificationMethod;
                $locked->first_verification_notes = $notes;
                $locked->approval_count = 1;
                $locked->status = PasswordRecoveryRequest::STATUS_APPROVED;
                $locked->expires_at = now()->addHours(self::APPROVED_TTL_HOURS);
            } else {
                throw ValidationException::withMessages(['request' => 'No further approval is required.']);
            }

            $locked->save();

            return ['request' => $locked->fresh(), 'fully_approved' => true];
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
     * Redeem using the initiating session bag only (request_id + token).
     * No posted capability alternative.
     */
    public function redeemFromInitiatorSession(array $sessionBag, string $newPassword, ?Request $httpRequest = null): User
    {
        $token = $sessionBag['token'] ?? null;
        $requestId = $sessionBag['request_id'] ?? null;
        if (! is_string($token) || $token === '' || ! is_string($requestId) || $requestId === '') {
            throw ValidationException::withMessages([
                'capability' => 'Recovery must be completed from the original initiating browser session.',
            ]);
        }

        return DB::transaction(function () use ($token, $requestId, $newPassword, $httpRequest) {
            $match = PasswordRecoveryRequest::query()
                ->whereKey($requestId)
                ->lockForUpdate()
                ->first();

            if ($match === null) {
                throw ValidationException::withMessages([
                    'capability' => 'Invalid or expired recovery credential.',
                ]);
            }

            $this->expireIfNeeded($match);
            $match->refresh();

            if ($match->status !== PasswordRecoveryRequest::STATUS_APPROVED) {
                throw ValidationException::withMessages([
                    'capability' => 'Invalid or expired recovery credential.',
                ]);
            }

            if (! $match->initiator_token_hash || ! Hash::check($token, $match->initiator_token_hash)) {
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

            $outcome = $this->revocation->revokeAllSessionsAndTokens($user, $httpRequest);

            $match->status = PasswordRecoveryRequest::STATUS_REDEEMED;
            $match->redeemed_at = now();
            $match->initiator_token_hash = null;
            $match->sessions_revoked_at = now();
            $match->revocation_outcome = $outcome['outcome'];
            $match->revocation_details = $outcome['details'];
            $match->save();

            Log::info('Offline recovery redeemed', [
                'request_id' => $match->id,
                'user_id' => $user->id,
                'revocation' => $outcome['outcome'],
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
