<?php

namespace App\Models\Auth;

use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Single-use activation credential for Provisioned authentication accounts.
 *
 * Raw token is never persisted. Usable only when not consumed, not invalidated,
 * not expired, and purpose is account_activation.
 */
class AccountActivationCredential extends Model
{
    use HasUuids;

    public const PURPOSE_ACCOUNT_ACTIVATION = 'account_activation';

    protected $table = 'account_activation_credentials';

    protected $fillable = [
        'user_id',
        'token_hash',
        'purpose',
        'expires_at',
        'consumed_at',
        'invalidated_at',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'consumed_at' => 'datetime',
        'invalidated_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isUsable(): bool
    {
        if ($this->consumed_at !== null || $this->invalidated_at !== null) {
            return false;
        }

        if ($this->expires_at === null || $this->expires_at->isPast()) {
            return false;
        }

        return $this->purpose === self::PURPOSE_ACCOUNT_ACTIVATION;
    }
}
