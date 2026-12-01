<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Offline identity-verified password recovery requests.
 *
 * Active uniqueness invariant:
 *   At most one pending|approved request per (user_id, school_id).
 *   Historical rejected/redeemed/expired rows may coexist.
 *
 * MySQL / MariaDB:
 *   Virtual generated column `active_marker` = 1 when status is pending or approved,
 *   NULL otherwise. Unique index on (user_id, school_id, active_marker).
 *   Multiple NULLs are allowed in a unique index on MySQL, so inactive rows do not collide.
 *
 * SQLite / PostgreSQL:
 *   Partial unique index WHERE status IN ('pending','approved').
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
            // Attempt timestamp only — success is indicated by revocation_outcome = complete.
            $table->timestamp('revocation_attempted_at')->nullable();
            $table->string('revocation_outcome', 32)->nullable();
            $table->json('revocation_details')->nullable();
            $table->timestamps();

            $table->index(['school_id', 'status']);
            $table->index(['user_id', 'status']);
            $table->index(['expires_at', 'status']);
        });

        $driver = Schema::getConnection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            // Generated marker is 1 for active rows, NULL for inactive (multiple NULLs allowed in unique index).
            DB::statement(
                "ALTER TABLE password_recovery_requests
                 ADD COLUMN active_marker TINYINT
                 GENERATED ALWAYS AS (CASE WHEN status IN ('pending','approved') THEN 1 ELSE NULL END) VIRTUAL"
            );
            DB::statement(
                'CREATE UNIQUE INDEX password_recovery_requests_active_unique
                 ON password_recovery_requests (user_id, school_id, active_marker)'
            );
        } elseif (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement(
                "CREATE UNIQUE INDEX password_recovery_requests_active_unique
                 ON password_recovery_requests (user_id, school_id)
                 WHERE status IN ('pending', 'approved')"
            );
        } else {
            throw new \RuntimeException(
                "password_recovery_requests active uniqueness is not defined for driver [{$driver}]. ".
                'Supported: mysql, mariadb, pgsql, sqlite.'
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('password_recovery_requests');
    }
};
