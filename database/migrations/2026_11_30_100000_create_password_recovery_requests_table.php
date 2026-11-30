<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offline identity-verified password recovery requests.
 *
 * Raw initiator tokens are never stored — only a one-way hash retained from
 * the holder-initiated browser session. Administrators never receive the token.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('password_recovery_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('school_id')->constrained('schools')->cascadeOnDelete();
            $table->string('status', 32)->default('pending');
            $table->timestamp('initiated_at');
            $table->timestamp('expires_at')->nullable();
            $table->foreignUuid('first_approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('second_approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('first_approved_at')->nullable();
            $table->timestamp('second_approved_at')->nullable();
            $table->unsignedTinyInteger('approval_count')->default(0);
            $table->string('identity_verification_method', 64)->nullable();
            $table->text('identity_verification_notes')->nullable();
            $table->foreignUuid('rejected_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->string('initiator_token_hash', 255)->nullable();
            $table->timestamp('redeemed_at')->nullable();
            $table->timestamp('sessions_revoked_at')->nullable();
            $table->timestamps();

            $table->index(['school_id', 'status']);
            $table->index(['user_id', 'status']);
            $table->index(['expires_at', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('password_recovery_requests');
    }
};
