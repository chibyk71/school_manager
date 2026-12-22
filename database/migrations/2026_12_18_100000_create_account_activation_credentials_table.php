<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purpose-bound, single-use, expiring credentials for provisional account activation.
 *
 * Raw token is never stored — only a hash. GET displays the form without consuming;
 * POST consumes atomically inside the activation transaction.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_activation_credentials', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('token_hash', 255);
            $table->string('purpose', 64)->default('account_activation');
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('invalidated_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'purpose']);
            $table->index(['expires_at']);
            $table->unique(['token_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_activation_credentials');
    }
};
