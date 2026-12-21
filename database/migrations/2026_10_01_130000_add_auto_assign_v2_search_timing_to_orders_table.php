<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Auto-Assign V2 — Phase 3K: search timing state of the (single, continuous) search of an order.
 * - search_last_attempt_at: instant of the last proposal attempt (any trigger); its 30 s slot is
 *   then considered attempted (search_retry_count stays the attempt counter).
 * - search_window_started_at: start of the current active 15 min window (reset by "Continue";
 *   time spent paused does not consume it). search_started_at stays the historical start.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dateTime('search_last_attempt_at')->nullable();
            $table->dateTime('search_window_started_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['search_last_attempt_at', 'search_window_started_at']);
        });
    }
};
