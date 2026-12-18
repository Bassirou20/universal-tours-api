<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le type d'un fournisseur (billets d'avion, assurances, hôtels, voitures, visas,
 * impôts et taxes, autre). La liste « Fournisseur » d'un billet ne propose que les
 * fournisseurs de billets, celle d'une assurance que les assureurs.
 * Les fournisseurs déjà enregistrés restent sans type (proposés partout) jusqu'à ce
 * que l'agence le précise, ou qu'ils servent pour la première fois dans une vente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fournisseurs', function (Blueprint $t) {
            $t->string('type', 20)->nullable()->after('nom');
            $t->index(['agency_id', 'type'], 'fournisseurs_agence_type_index');
        });
    }

    public function down(): void
    {
        Schema::table('fournisseurs', function (Blueprint $t) {
            $t->dropIndex('fournisseurs_agence_type_index');
            $t->dropColumn('type');
        });
    }
};
