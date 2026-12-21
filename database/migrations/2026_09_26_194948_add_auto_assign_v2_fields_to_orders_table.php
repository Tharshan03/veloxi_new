<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Auto-Assign V2 — Phase 1 (data foundations only, not read by any code yet).
 *
 * Search/proposal state of the future V2 engine, kept separate from orders.status.
 * search_status NULL = order not managed by V2 (all existing orders stay NULL, so no
 * existing order enters a V2 search). Future values: searching / proposed / found /
 * exhausted / cancelled_by_client.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dateTime('assignment_proposed_at')->nullable();
            $table->dateTime('search_started_at')->nullable();
            $table->double('search_radius_current')->nullable();
            $table->unsignedInteger('search_retry_count')->default(0);
            $table->string('search_status', 32)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn([
                'assignment_proposed_at',
                'search_started_at',
                'search_radius_current',
                'search_retry_count',
                'search_status',
            ]);
        });
    }
};
