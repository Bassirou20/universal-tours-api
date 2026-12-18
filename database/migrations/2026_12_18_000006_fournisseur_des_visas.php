<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le fournisseur d'une demande de visa (centre de visa, prestataire), comme pour les
 * réservations (2026_12_18_000001). Information interne : le client ne la voit jamais.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('demandes_visa', function (Blueprint $t) {
            $t->foreignId('fournisseur_id')->nullable()->after('montant_total')->constrained('fournisseurs')->nullOnDelete();
            $t->string('fournisseur_nom', 150)->nullable()->after('fournisseur_id');
        });
    }

    public function down(): void
    {
        Schema::table('demandes_visa', function (Blueprint $t) {
            $t->dropConstrainedForeignId('fournisseur_id');
            $t->dropColumn('fournisseur_nom');
        });
    }
};
