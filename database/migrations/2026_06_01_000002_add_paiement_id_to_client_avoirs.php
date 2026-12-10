<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lien direct entre une ligne d'avoir et le paiement qui l'a générée.
 *
 * Un règlement « par avoir » crée un Paiement(mode='avoir') ET une ligne
 * ClientAvoir(utilisation) miroir. Pour pouvoir ANNULER/AJUSTER précisément ce
 * miroir quand le paiement est supprimé ou modifié, on relie les deux par
 * paiement_id (jusqu'ici ils n'étaient reliés que par facture_id + timing, trop
 * fragile). nullOnDelete : si un paiement est supprimé hors de notre logique, on
 * ne casse pas la FK (la ligne d'avoir est dénouée plutôt que bloquée).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_avoirs', function (Blueprint $table) {
            $table->foreignId('paiement_id')
                ->nullable()
                ->after('facture_id')
                ->constrained('paiements')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('client_avoirs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('paiement_id');
        });
    }
};
