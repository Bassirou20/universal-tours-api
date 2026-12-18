<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le fournisseur auprès de qui l'agence achète un billet ou une assurance
 * (compagnie, consolidateur, assureur…), choisi parmi ses fournisseurs enregistrés.
 * Le nom est gardé avec la vente : c'est lui que reprend la dépense d'achat.
 * Information interne : le client ne la voit jamais.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $t) {
            $t->foreignId('fournisseur_id')->nullable()->after('montant_total')->constrained('fournisseurs')->nullOnDelete();
            $t->string('fournisseur_nom', 150)->nullable()->after('fournisseur_id');
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $t) {
            $t->dropConstrainedForeignId('fournisseur_id');
            $t->dropColumn('fournisseur_nom');
        });
    }
};
