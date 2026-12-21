<?php

namespace Database\Seeders;

use App\Models\ContractVersion;
use Illuminate\Database\Seeder;

/**
 * DEC-024 — Premiere version du contrat livreur.
 *
 * TEXTE PROVISOIRE : il doit etre remplace par le contrat reel valide
 * juridiquement (LEG-012) AVANT toute mise en service. Une fois une version
 * publiee et acceptee, elle ne doit plus etre modifiee : creer une version
 * suivante a la place.
 *
 * Lancement : php artisan db:seed --class=ContractVersionSeeder
 */
class ContractVersionSeeder extends Seeder
{
    public function run(): void
    {
        ContractVersion::updateOrCreate(
            ['audience' => 'delivery_man', 'version' => '1.0'],
            [
                'title'        => 'Contrat de prestation - Livreur',
                'content'      => "TEXTE PROVISOIRE - A REMPLACER PAR LE CONTRAT VALIDE.\n\n"
                    . "Ce document doit contenir le contrat de prestation complet "
                    . "soumis au livreur independant avant toute mise en service.",
                'is_active'    => true,
                'published_at' => now(),
            ]
        );
    }
}
