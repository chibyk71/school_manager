<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Offline identity-verified password recovery requests.
 * Partial unique index enforces one active (pending|approved) request per user+school.
 * SQLite: unique index on expression is limited; use unique index on (user_id, school_id, status)
 * is insufficient — we create a filtered unique index where the driver supports it,
 * otherwise rely on transactional lock + collision handling.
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
            $table->string('first_verification_method', 64)->nullable();
            $table->text('first_verification_notes')->nullable();
            $table->string('second_verification_method', 64)->nullable();
            $table->text('second_verification_notes')->nullable();
            $table->unsignedTinyInteger('approval_count')->default(0);
            $table->foreignUuid('rejected_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->string('initiator_token_hash', 255)->nullable();
            $table->timestamp('redeemed_at')->nullable();
            $table->timestamp('sessions_revoked_at')->nullable();
            $table->string('revocation_outcome', 32)->nullable();
            $table->json('revocation_details')->nullable();
            $table->timestamps();

            $table->index(['school_id', 'status']);
            $table->index(['user_id', 'status']);
            $table->index(['expires_at', 'status']);
        });

        $driver = Schema::getConnection()->getDriverName();
        if (in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
            // One active recovery per account+school (pending or approved).
            DB::statement(
                'CREATE UNIQUE INDEX password_recovery_requests_active_unique
                 ON password_recovery_requests (user_id, school_id)
                 WHERE status IN (\'pending\', \'approved\')'
            );
        }
        // SQLite: partial unique indexes supported since 3.8+ with WHERE clause.
        if ($driver === 'sqlite') {
            DB::statement(
                'CREATE UNIQUE INDEX password_recovery_requests_active_unique
                 ON password_recovery_requests (user_id, school_id)
                 WHERE status IN (\'pending\', \'approved\')'
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('password_recovery_requests');
    }
};
