<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Identité saisie une seule fois, et couples de fiches que l'agence a dit distincts. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $t) {
            $t->date('date_naissance')->nullable()->after('pays');
            $t->string('passeport_numero', 40)->nullable()->after('date_naissance');
            $t->date('passeport_expiration')->nullable()->after('passeport_numero');
        });
        Schema::table('agencies', fn (Blueprint $t) => $t->json('doublons_ignores')->nullable()->after('voyage_reglages'));
    }

    public function down(): void
    {
        Schema::table('agencies', fn (Blueprint $t) => $t->dropColumn('doublons_ignores'));
        Schema::table('clients', fn (Blueprint $t) => $t->dropColumn(['date_naissance', 'passeport_numero', 'passeport_expiration']));
    }
};
