<?php

namespace App\Services\Auth;

use App\Models\Auth\PasswordRecoveryRequest;
use App\Models\School;
use App\Models\User;
use App\Services\UserManagement\UserAccountService;
use Illuminate\Database\QueryException;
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
 * Redemption requires the initiating session bag (request_id + token).
 *
 * Active uniqueness: MySQL generated active_marker unique index / partial unique
 * on SQLite/pgsql + transactional lockForUpdate. Unique collisions are handled
 * narrowly; unrelated DB failures are rethrown.
 *
 * Final expiry: pending|approved rows with null or past expires_at are expired
 * before approve, reject, or redeem may proceed.
 *
 * Dual approval: DISABLED until Authorization defines privileged accounts.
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
    ) {}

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
                    $this->expireIfNeeded($existing);
                    $existing->refresh();

                    if (in_array($existing->status, [
                        PasswordRecoveryRequest::STATUS_PENDING,
                        PasswordRecoveryRequest::STATUS_APPROVED,
                    ], true)) {
                        return ['message' => $message, 'request_id' => $existing->id, 'initiator_token_plain' => null];
                    }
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
        } catch (QueryException $e) {
            if ($this->isActiveUniquenessViolation($e)) {
                Log::info('Offline recovery initiate uniqueness collision', [
                    'user_id' => $account->id,
                    'school_id' => $school->id,
                ]);

                $this->expireStaleRequests($account->id, $school->id);

                $existing = PasswordRecoveryRequest::query()
                    ->where('user_id', $account->id)
                    ->where('school_id', $school->id)
                    ->whereIn('status', [
                        PasswordRecoveryRequest::STATUS_PENDING,
                        PasswordRecoveryRequest::STATUS_APPROVED,
                    ])
                    ->first();

                return [
                    'message' => $message,
                    'request_id' => $existing?->id,
                    'initiator_token_plain' => null,
                ];
            }

            throw $e;
        }
    }

    /**
     * @return array{request: PasswordRecoveryRequest, fully_approved: bool}
     */
    public function approve(
        PasswordRecoveryRequest $request,
        User $approver,
        string $verificationMethod,
        ?string $notes = null,
    ): array {
        $method = trim($verificationMethod);
        if ($method === '') {
            throw ValidationException::withMessages([
                'identity_verification_method' => 'Identity verification method is required.',
            ]);
        }

        return DB::transaction(function () use ($request, $approver, $method, $notes) {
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

            // Dual approval disabled pending product decision on privileged accounts.
            $locked->first_approver_id = $approver->id;
            $locked->first_approved_at = now();
            $locked->first_verification_method = $method;
            $locked->first_verification_notes = $notes;
            $locked->approval_count = 1;
            $locked->status = PasswordRecoveryRequest::STATUS_APPROVED;
            $locked->expires_at = now()->addHours(self::APPROVED_TTL_HOURS);
            $locked->save();

            Log::info('Offline recovery approved', [
                'request_id' => $locked->id,
                'user_id' => $locked->user_id,
                'school_id' => $locked->school_id,
                'approver_id' => $approver->id,
            ]);

            return ['request' => $locked->fresh(), 'fully_approved' => true];
        });
    }

    public function reject(PasswordRecoveryRequest $request, User $rejector, ?string $reason = null): PasswordRecoveryRequest
    {
        return DB::transaction(function () use ($request, $rejector, $reason) {
            $locked = PasswordRecoveryRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            $this->expireIfNeeded($locked);
            $locked->refresh();

            if ($locked->status === PasswordRecoveryRequest::STATUS_EXPIRED) {
                throw ValidationException::withMessages(['request' => 'This recovery request has expired.']);
            }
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

            Log::info('Offline recovery rejected', [
                'request_id' => $locked->id,
                'user_id' => $locked->user_id,
                'school_id' => $locked->school_id,
                'rejector_id' => $rejector->id,
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Redeem using the initiating session bag only.
     * Password is not committed if required revocation fails.
     */
    public function redeemFromInitiatorSession(array $sessionBag, string $newPassword, ?Request $httpRequest = null): User
    {
        $token = $sessionBag['token'] ?? null;
        $requestId = $sessionBag['request_id'] ?? null;
        if (! is_string($token) || $token === '' || ! is_string($requestId) || $requestId === '') {
            throw ValidationException::withMessages([
                'password' => 'Recovery must be completed from the original initiating browser session.',
            ]);
        }

        // Phase 1: validate + lock, attempt revocation, persist audit on any outcome.
        // Revocation has external side effects that DB rollback cannot undo — audit must
        // commit even when recovery cannot complete.
        $prepared = DB::transaction(function () use ($token, $requestId, $httpRequest) {
            $match = PasswordRecoveryRequest::query()
                ->whereKey($requestId)
                ->lockForUpdate()
                ->first();

            if ($match === null) {
                throw ValidationException::withMessages([
                    'password' => 'Invalid or expired recovery credential.',
                ]);
            }

            $this->expireIfNeeded($match);
            $match->refresh();

            if ($match->status !== PasswordRecoveryRequest::STATUS_APPROVED) {
                throw ValidationException::withMessages([
                    'password' => 'Invalid or expired recovery credential.',
                ]);
            }

            if (! $match->initiator_token_hash || ! Hash::check($token, $match->initiator_token_hash)) {
                throw ValidationException::withMessages([
                    'password' => 'Invalid or expired recovery credential.',
                ]);
            }

            $user = User::query()->whereKey($match->user_id)->lockForUpdate()->firstOrFail();
            if (! $user->canAuthenticate()) {
                throw ValidationException::withMessages(['password' => 'Account is not eligible to recover.']);
            }

            // External side effects (sessions/tokens/devices) — not rolled back with this txn.
            $outcome = $this->revocation->revokeAllSessionsAndTokens($user, $httpRequest);

            $match->revocation_attempted_at = now();
            $match->revocation_outcome = $outcome['outcome'];
            $match->revocation_details = $outcome['details'];
            $match->save();

            return [
                'match_id' => $match->id,
                'user_id' => $user->id,
                'outcome' => $outcome,
            ];
        });

        // Fail closed: only OUTCOME_COMPLETE permits password change. Incomplete
        // unsupported backends (file/cookie/redis sessions) must not redeem.
        if (! SessionRevocationService::isRecoveryEligible($prepared['outcome'])) {
            throw ValidationException::withMessages([
                'password' => 'Password recovery could not complete session revocation. Contact an administrator.',
            ]);
        }

        // Phase 2: password update + credential consumption only after successful revocation.
        return DB::transaction(function () use ($prepared, $newPassword) {
            $match = PasswordRecoveryRequest::query()
                ->whereKey($prepared['match_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $this->expireIfNeeded($match);
            $match->refresh();

            // Concurrent redeem, prior consumption, or final expiry after phase 1.
            if ($match->status !== PasswordRecoveryRequest::STATUS_APPROVED
                || ! $match->initiator_token_hash
            ) {
                throw ValidationException::withMessages([
                    'password' => 'Invalid or expired recovery credential.',
                ]);
            }

            $user = User::query()->whereKey($prepared['user_id'])->lockForUpdate()->firstOrFail();

            $user->forceFill([
                'password' => $newPassword,
                'force_password_change' => false,
            ])->save();
            $this->accounts->setForcePasswordChange($user->fresh(), false);

            $match->status = PasswordRecoveryRequest::STATUS_REDEEMED;
            $match->redeemed_at = now();
            $match->initiator_token_hash = null;
            $match->save();

            Log::info('Offline recovery redeemed', [
                'request_id' => $match->id,
                'user_id' => $user->id,
                'school_id' => $match->school_id,
                'revocation' => $prepared['outcome']['outcome'] ?? null,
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
            ->where(function ($inner) {
                $inner->whereNull('expires_at')
                    ->orWhere('expires_at', '<=', now());
            });

        if ($userId) {
            $q->where('user_id', $userId);
        }
        if ($schoolId) {
            $q->where('school_id', $schoolId);
        }

        return $q->update(['status' => PasswordRecoveryRequest::STATUS_EXPIRED]);
    }

    /**
     * Final expiry: active rows with a missing or past expires_at become expired.
     */
    protected function expireIfNeeded(PasswordRecoveryRequest $request): void
    {
        if (! in_array($request->status, [
            PasswordRecoveryRequest::STATUS_PENDING,
            PasswordRecoveryRequest::STATUS_APPROVED,
        ], true)) {
            return;
        }

        $expired = $request->expires_at === null || $request->expires_at->isPast();
        if (! $expired) {
            return;
        }

        $request->status = PasswordRecoveryRequest::STATUS_EXPIRED;
        $request->save();
    }

    protected function isActiveUniquenessViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? '');
        $driverCode = (int) ($e->errorInfo[1] ?? 0);
        $msg = strtolower($e->getMessage());

        // Prefer the named active uniqueness index; fall back to generic duplicate
        // only when the message clearly names this table.
        $namesActiveIndex = str_contains($msg, 'password_recovery_requests_active_unique')
            || str_contains($msg, 'active_unique');
        $namesThisTable = str_contains($msg, 'password_recovery_requests');

        // MySQL/MariaDB duplicate key
        if ($driverCode === 1062 || $sqlState === '23000') {
            return $namesActiveIndex || ($namesThisTable && str_contains($msg, 'duplicate'));
        }
        // PostgreSQL unique_violation
        if ($sqlState === '23505') {
            return $namesActiveIndex || $namesThisTable;
        }
        // SQLite
        if (str_contains($msg, 'unique constraint') || str_contains($msg, 'unique index')) {
            return $namesActiveIndex || $namesThisTable;
        }

        return false;
    }
}
