<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Auto-Assign V2 — Phase 1 (data foundations only, not read by any code yet).
 *
 * - is_available: Driver's voluntary operational availability. Distinct from users.status
 *   (account authorization). Defaults to 0 so that no existing Driver becomes eligible
 *   before explicitly enabling availability.
 * - last_assigned_at: fairness timestamp. NULL = no V2 assignment recorded yet.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_available')->default(false);
            $table->dateTime('last_assigned_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['is_available', 'last_assigned_at']);
        });
    }
};
