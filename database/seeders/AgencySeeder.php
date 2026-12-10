<?php

namespace Database\Seeders;

use App\Models\Agency;
use Illuminate\Database\Seeder;

/**
 * Seeder de l'agence par défaut "Universal Tours".
 *
 * DOIT être exécuté EN PREMIER (avant tout autre seeder),
 * car toutes les données existantes seront rattachées à cette agence
 * lors de l'étape 2 (ajout de `agency_id` aux users et autres tables).
 *
 * Idempotent : ré-exécutable sans risque (updateOrCreate sur slug).
 */
class AgencySeeder extends Seeder
{
    public function run(): void
    {
        Agency::updateOrCreate(
            ['slug' => 'universal-tours'],
            [
                'name'           => 'Universal Tours',
                'ref_prefix'     => 'UTA',
                'email_contact'  => 'contact@universal-tours.com',
                'phone'          => '+221 77 579 96 01',
                'timezone'       => 'Africa/Dakar',
                'currency'       => 'XOF',
                'language'       => 'fr',
                'plan'           => Agency::PLAN_ENTERPRISE,  // agence "maison" = enterprise illimité
                'status'         => Agency::STATUS_ACTIVE,
                'subscribed_at'  => now(),
            ]
        );

        $this->command->info('Agence par défaut "Universal Tours" créée (id=1).');
    }
}
