<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un mouvement d'avoir s'annule avec un motif et reste visible, comme un paiement :
 * il ne s'efface plus. Un mouvement annulé ne compte dans aucun solde.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_avoirs', function (Blueprint $t) {
            $t->timestamp('annule_le')->nullable();
            $t->foreignId('annule_par')->nullable()->constrained('users')->nullOnDelete();
            $t->string('motif_annulation', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('client_avoirs', function (Blueprint $t) {
            $t->dropConstrainedForeignId('annule_par');
            $t->dropColumn(['annule_le', 'motif_annulation']);
        });
    }
};
