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
 * PRODUCT DECISION — dual approval:
 * No authoritative privileged-account classification exists in the current
 * Authorization model for recovery. Dual approval is therefore DISABLED
 * (requiresDualApproval always false). Enabling dual approval requires an
 * explicit product decision naming the privilege source (role, permission, or
 * capability catalogue). Do not invent one here.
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
        'first_verification_method',
        'first_verification_notes',
        'second_verification_method',
        'second_verification_notes',
        'approval_count',
        'rejected_by_id',
        'rejected_at',
        'rejection_reason',
        'initiator_token_hash',
        'redeemed_at',
        'revocation_attempted_at',
        'revocation_outcome',
        'revocation_details',
    ];

    protected $casts = [
        'initiated_at' => 'datetime',
        'expires_at' => 'datetime',
        'first_approved_at' => 'datetime',
        'second_approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'redeemed_at' => 'datetime',
        'revocation_attempted_at' => 'datetime',
        'approval_count' => 'integer',
        'revocation_details' => 'array',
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
     * Dual approval is disabled until product defines privileged accounts.
     */
    public function requiresDualApproval(): bool
    {
        return false;
    }
}
