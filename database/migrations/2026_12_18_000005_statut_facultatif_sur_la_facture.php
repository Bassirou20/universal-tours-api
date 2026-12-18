<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** « Payée », « À régler »… ne s'écrit sur la facture que si l'agence le demande. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agencies', function (Blueprint $t) {
            $t->boolean('facture_afficher_statut')->default(false)->after('invoice_footer');
        });
    }

    public function down(): void
    {
        Schema::table('agencies', fn (Blueprint $t) => $t->dropColumn('facture_afficher_statut'));
    }
};
