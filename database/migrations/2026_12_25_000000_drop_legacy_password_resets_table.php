<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * R13 secrets migration: Laravel's password broker already uses
 * password_reset_tokens. Offline recovery stores only hashed initiator
 * tokens on password_recovery_requests. Drop the legacy password_resets
 * table if it still exists so plaintext-era reset rows cannot linger.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('password_resets');
    }

    public function down(): void
    {
        // Intentionally empty: do not recreate the legacy plaintext-era table.
    }
};
