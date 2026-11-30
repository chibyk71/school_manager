<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offline identity-verified password recovery requests.
 *
 * Raw recovery credentials are never stored — only a one-way hash of the
 * single-use capability issued after administrator approval.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('password_recovery_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('school_id')->constrained('schools')->cascadeOnDelete();
            $table->string('status', 32)->default('pending'); // pending|approved|rejected|redeemed|expired
            $table->timestamp('initiated_at');
            $table->foreignUuid('first_approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('second_approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedTinyInteger('approval_count')->default(0);
            $table->text('rejection_reason')->nullable();
            $table->string('capability_hash', 255)->nullable();
            $table->timestamp('capability_expires_at')->nullable();
            $table->timestamp('redeemed_at')->nullable();
            $table->timestamps();

            $table->index(['school_id', 'status']);
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('password_recovery_requests');
    }
};
