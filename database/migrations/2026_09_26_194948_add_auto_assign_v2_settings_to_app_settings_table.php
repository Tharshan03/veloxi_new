<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Auto-Assign V2 — Phase 1 (configuration foundations only, not read by any code yet).
 *
 * Validated V2 launch defaults. Radii are always in km, independently of the existing
 * app_settings.distance / distance_unit, which are NOT touched (current test value kept).
 * The single existing app_settings row receives these defaults through the column defaults.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->unsignedInteger('max_active_orders')->default(5);
            $table->unsignedInteger('gps_max_age_minutes')->default(5);
            $table->double('initial_search_radius_km')->default(2);
            $table->double('search_radius_step_km')->default(1);
            $table->double('max_search_radius_km')->default(7);
            $table->unsignedInteger('auto_assign_retry_interval_seconds')->default(30);
            $table->unsignedInteger('max_initial_search_duration_minutes')->default(15);
            $table->unsignedInteger('assignment_response_timeout_seconds')->default(120); // product decision 2026-10-02 (3N-D): 120 s proposal window
            $table->unsignedInteger('close_driver_tolerance_meters')->default(500);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->dropColumn([
                'max_active_orders',
                'gps_max_age_minutes',
                'initial_search_radius_km',
                'search_radius_step_km',
                'max_search_radius_km',
                'auto_assign_retry_interval_seconds',
                'max_initial_search_duration_minutes',
                'assignment_response_timeout_seconds',
                'close_driver_tolerance_meters',
            ]);
        });
    }
};
