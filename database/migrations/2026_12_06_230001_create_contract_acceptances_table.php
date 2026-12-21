<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DEC-024 (2026-12-06) — Preuve d'acceptation du contrat, confirmee par OTP.
 *
 * Niveau retenu : signature electronique simple (eIDAS), appuyee sur un
 * dossier de preuve. La valeur juridique reste A VALIDER (LEG-012).
 * Les horodatages sont poses par le serveur, jamais par l'application.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contract_acceptances', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('contract_version_id');
            // Copies figees : restent exactes meme si la version evolue.
            $table->string('contract_version');
            $table->string('contract_hash', 64)->nullable();
            // OTP de confirmation.
            $table->string('otp_code')->nullable();
            $table->dateTime('otp_sent_at')->nullable();
            $table->dateTime('otp_verified_at')->nullable();
            // Acceptation effective.
            $table->dateTime('accepted_at')->nullable();
            $table->string('channel')->default('email');
            $table->string('app_version')->nullable();
            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->foreign('contract_version_id')->references('id')->on('contract_versions')->onDelete('cascade');
            $table->index(['user_id', 'contract_version_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contract_acceptances');
    }
};
