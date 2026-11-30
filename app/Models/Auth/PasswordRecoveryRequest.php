<?php

namespace App\Models\Auth;

use App\Models\School;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
        'first_approver_id',
        'second_approver_id',
        'approval_count',
        'rejection_reason',
        'capability_hash',
        'capability_expires_at',
        'redeemed_at',
    ];

    protected $casts = [
        'initiated_at' => 'datetime',
        'capability_expires_at' => 'datetime',
        'redeemed_at' => 'datetime',
        'approval_count' => 'integer',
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

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    /**
     * Privileged recovery targets require two distinct school-scoped approvers.
     *
     * Integration point: Authorization domain may later replace this with an
     * explicit catalogue capability. Until then, super-admin or school admin role
     * on the target account is treated as privileged.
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
            // School-scoped admin role for the recovery school.
            if ($user->hasRole('admin', $this->school)) {
                return true;
            }
        }

        return false;
    }
}
