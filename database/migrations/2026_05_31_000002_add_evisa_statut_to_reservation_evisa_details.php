<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cycle de vie consulaire d'un dossier e-visa.
 *
 * Distinct du `statut` générique de la réservation (qui pilote la facturation /
 * l'annulation) : ici on suit l'avancement métier propre au visa, du dossier
 * en constitution jusqu'à la restitution du passeport.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservation_evisa_details', function (Blueprint $table) {
            $table->string('evisa_statut', 20)
                  ->default('constitution')
                  ->after('duree_sejour');
        });
    }

    public function down(): void
    {
        Schema::table('reservation_evisa_details', function (Blueprint $table) {
            $table->dropColumn('evisa_statut');
        });
    }
};
