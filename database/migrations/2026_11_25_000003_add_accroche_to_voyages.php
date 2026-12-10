<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Accroche choisie par l'agence pour les annonces d'un voyage. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voyages', fn (Blueprint $t) => $t->string('accroche', 200)->nullable()->after('duree'));
    }

    public function down(): void
    {
        Schema::table('voyages', fn (Blueprint $t) => $t->dropColumn('accroche'));
    }
};
