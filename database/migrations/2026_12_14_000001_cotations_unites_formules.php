<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cotation plus complète :
 *  - voyageurs : enfants et adultes en chambre individuelle, à côté des adultes payants ;
 *  - formules : 2 ou 3 prix pour la même proposition (hôtel 3 ou 4 étoiles…) ;
 *  - programme jour par jour et photo de couverture, pour la proposition ;
 *  - envoyee_le : date d'envoi, pour relancer le client après quelques jours ;
 *  - lignes : devise (XOF ou EUR), capacité d'une chambre ou d'un véhicule, coût enfant,
 *    coût en individuelle et formule. « unite » (nuit, jour, repas…) existait déjà.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cotations', function (Blueprint $table) {
            $table->unsignedSmallInteger('enfants')->default(0)->after('pax_payants');
            $table->unsignedSmallInteger('individuelles')->default(0)->after('enfants');
            $table->json('formules')->nullable()->after('prix_impose');
            $table->string('formule_choisie', 8)->nullable()->after('formules');
            $table->json('programme')->nullable()->after('inclus');
            $table->string('photo_path')->nullable()->after('programme');
            $table->timestamp('envoyee_le')->nullable()->after('statut');
        });

        Schema::table('cotation_lignes', function (Blueprint $table) {
            $table->string('devise', 3)->default('XOF')->after('cout_unitaire');
            $table->unsignedSmallInteger('capacite')->nullable()->after('type');
            $table->decimal('cout_enfant', 14, 2)->nullable()->after('capacite');
            $table->decimal('cout_individuelle', 14, 2)->nullable()->after('cout_enfant');
            $table->string('formule', 8)->nullable()->after('cout_individuelle');
        });
    }

    public function down(): void
    {
        Schema::table('cotation_lignes', function (Blueprint $table) {
            $table->dropColumn(['devise', 'capacite', 'cout_enfant', 'cout_individuelle', 'formule']);
        });
        Schema::table('cotations', function (Blueprint $table) {
            $table->dropColumn(['enfants', 'individuelles', 'formules', 'formule_choisie', 'programme', 'photo_path', 'envoyee_le']);
        });
    }
};
