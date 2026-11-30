<?php

namespace App\Models\Auth;

use App\Models\School;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Offline identity-verified recovery request.
 *
 * initiator_token_hash: one-way hash of the holder-only token issued at initiation.
 * Administrators never store or retrieve the plaintext token.
 *
 * PRODUCT DECISION — privileged dual approval:
 * requiresDualApproval() uses Laratrust super-admin / school-scoped admin as a
 * provisional signal. Authorization domain has not defined an authoritative
 * privilege catalogue for recovery. Do not expand roles here; request clarification
 * if dual approval must use a different classification.
 */
class PasswordRecoveryRequest extends Model
{
    use HasUuids;

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_REDEEMED = 'redeemed';

    public const STATUS_EXPIRED = 'expired';

    protected $table = 'password_recovery_requests';

    protected $fillable = [
        'user_id',
        'school_id',
        'status',
        'initiated_at',
        'expires_at',
        'first_approver_id',
        'second_approver_id',
        'first_approved_at',
        'second_approved_at',
        'approval_count',
        'identity_verification_method',
        'identity_verification_notes',
        'rejected_by_id',
        'rejected_at',
        'rejection_reason',
        'initiator_token_hash',
        'redeemed_at',
        'sessions_revoked_at',
    ];

    protected $casts = [
        'initiated_at' => 'datetime',
        'expires_at' => 'datetime',
        'first_approved_at' => 'datetime',
        'second_approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'redeemed_at' => 'datetime',
        'sessions_revoked_at' => 'datetime',
        'approval_count' => 'integer',
    ];

    protected $hidden = [
        'initiator_token_hash',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function firstApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'first_approver_id');
    }

    public function secondApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'second_approver_id');
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    /**
     * Provisional privileged-account signal for dual approval.
     * UNRESOLVED PRODUCT DECISION: replace with Authorization catalogue when available.
     */
    public function requiresDualApproval(): bool
    {
        $user = $this->user;
        if ($user === null) {
            return false;
        }

        if (method_exists($user, 'hasRole')) {
            if ($user->hasRole('super-admin')) {
                return true;
            }
            if ($this->school && $user->hasRole('admin', $this->school)) {
                return true;
            }
        }

        return false;
    }
}
