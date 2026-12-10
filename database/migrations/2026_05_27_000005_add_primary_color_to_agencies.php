<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ajout du champ `primary_color` à `agencies` pour personnalisation visuelle.
 *
 * Stocke un code hex (#RRGGBB) sur 7 caractères max.
 * Par défaut : couleur Universal Tours navy = #052468
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agencies', function (Blueprint $table) {
            $table->string('primary_color', 7)->default('#052468')->after('language')
                ->comment('Couleur primaire de l\'agence (hex #RRGGBB) — utilisée dans sidebar, factures, emails');
        });
    }

    public function down(): void
    {
        Schema::table('agencies', function (Blueprint $table) {
            $table->dropColumn('primary_color');
        });
    }
};
