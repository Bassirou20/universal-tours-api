<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dépenses d'achat automatiques des réservations (montant hors fees).
 *  - depenses.source : 'reservation' pour les dépenses tenues par l'application
 *    (les dépenses saisies à la main restent à null) ;
 *  - reprise de l'historique : une dépense « Achat » par billet / assurance existant
 *    (voir ReservationDepenseService::syncAll, idempotent).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('depenses', function (Blueprint $table) {
            $table->string('source', 30)->nullable()->after('reservation_id');
            $table->index(['reservation_id', 'source']);
        });

        \App\Services\ReservationDepenseService::syncAll();
    }

    public function down(): void
    {
        DB::table('depenses')->where('source', 'reservation')->delete();
        Schema::table('depenses', function (Blueprint $table) {
            $table->dropIndex(['reservation_id', 'source']);
            $table->dropColumn('source');
        });
    }
};
