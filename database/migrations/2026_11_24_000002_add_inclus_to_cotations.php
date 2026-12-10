<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** « Ce qui est inclus » : texte libre montré au client, sans lien avec les lignes de coût. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cotations', function (Blueprint $table) {
            $table->text('inclus')->nullable()->after('statut');
        });
    }

    public function down(): void
    {
        Schema::table('cotations', function (Blueprint $table) {
            $table->dropColumn('inclus');
        });
    }
};
