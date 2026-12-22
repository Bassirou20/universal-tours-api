<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Une tâche peut avoir une heure (« demain à 10 h ») : un e-mail part un peu avant.
 * rappel_heure_le : quand ce rappel est parti, pour ne l'envoyer qu'une fois.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('taches', function (Blueprint $t) {
            $t->time('heure')->nullable()->after('echeance');
            $t->timestamp('rappel_heure_le')->nullable()->after('heure');
        });
    }

    public function down(): void
    {
        Schema::table('taches', function (Blueprint $t) {
            $t->dropColumn(['heure', 'rappel_heure_le']);
        });
    }
};
