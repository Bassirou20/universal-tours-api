<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TVA au choix de chaque agence, sur ses frais, ajoutée au prix.
 *
 *  - agencies.tva_active / tva_taux : le réglage (désactivé par défaut, 18 %) ;
 *  - reservations, demandes_visa, factures : tva_taux (le taux figé à la création, vide = sans
 *    TVA) et montant_tva. Rien de ce qui existe ne change : tout reste sans TVA.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agencies', function (Blueprint $t) {
            $t->boolean('tva_active')->default(false)->after('paiement_whatsapp');
            $t->decimal('tva_taux', 5, 2)->default(18)->after('tva_active');
        });

        foreach (['reservations', 'demandes_visa', 'factures'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->decimal('tva_taux', 5, 2)->nullable()->after('montant_total');
                $t->decimal('montant_tva', 12, 2)->default(0)->after('tva_taux');
            });
        }
    }

    public function down(): void
    {
        foreach (['reservations', 'demandes_visa', 'factures'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn(['tva_taux', 'montant_tva']));
        }
        Schema::table('agencies', fn (Blueprint $t) => $t->dropColumn(['tva_active', 'tva_taux']));
    }
};
