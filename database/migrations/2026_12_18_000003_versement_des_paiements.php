<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un versement réglé en plusieurs modes (une partie par avoir, une en espèces, une par
 * Wave…) : un paiement par mode, reliés par `versement` pour n'en faire qu'un seul reçu.
 * À ne pas confondre avec `lot`, les parts d'un paiement réparti sur les achats d'un dossier.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('paiements', function (Blueprint $t) {
            $t->uuid('versement')->nullable()->after('lot')->index();
        });
    }

    public function down(): void
    {
        Schema::table('paiements', function (Blueprint $t) {
            $t->dropIndex(['versement']);
            $t->dropColumn('versement');
        });
    }
};
