<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Auto-Assign V2 — Phase 3J: authoritative V2 exclusions (Driver refused / let expire a proposal).
 * One row per (order, Driver) for the whole life of the order (one order = one continuous search).
 * Legacy orders.cancelled_delivery_man_ids is NOT used by V2.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_driver_exclusions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('delivery_man_id');
            $table->enum('reason', ['refused', 'expired']);
            $table->dateTime('assignment_proposed_at');
            $table->timestamps();

            $table->unique(['order_id', 'delivery_man_id']);
            $table->index('delivery_man_id');
            $table->foreign('order_id')->references('id')->on('orders')->onDelete('cascade');
            $table->foreign('delivery_man_id')->references('id')->on('users')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_driver_exclusions');
    }
};
