<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DEC-024 (2026-12-06) — Versions du contrat / CGU soumises a acceptation.
 *
 * Une version publiee ne doit jamais etre modifiee : toute evolution cree une
 * nouvelle ligne. L'empreinte (content_hash) fige le texte accepte.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contract_versions', function (Blueprint $table) {
            $table->id();
            // Public vise : delivery_man, client, merchant...
            $table->string('audience')->default('delivery_man')->index();
            $table->string('version');
            $table->string('title')->nullable();
            $table->longText('content')->nullable();
            // Chemin ou URL du PDF conserve, si le texte est fourni en fichier.
            $table->string('document_path')->nullable();
            // SHA-256 du contenu accepte.
            $table->string('content_hash', 64)->nullable();
            $table->boolean('is_active')->default(false)->index();
            $table->dateTime('published_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['audience', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contract_versions');
    }
};
