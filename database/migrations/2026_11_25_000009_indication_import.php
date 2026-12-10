<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ce que le fichier d'origine disait du paiement : une indication, jamais un encaissement. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', fn (Blueprint $t) => $t->string('import_paiement', 160)->nullable()->after('import_source'));
    }

    public function down(): void
    {
        Schema::table('reservations', fn (Blueprint $t) => $t->dropColumn('import_paiement'));
    }
};
