<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dossiers clients, étape 1 : un dossier regroupe les réservations, demandes de visa et
 * inscriptions d'un même client pour un même voyage. Rien ne change pour l'argent :
 * chaque élément garde sa facture, le dossier additionne.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dossiers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('agency_id')->constrained()->cascadeOnDelete();
            $t->foreignId('client_id')->constrained('clients')->restrictOnDelete();
            $t->string('reference', 40)->unique();
            $t->string('titre', 150)->nullable();
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['agency_id', 'client_id']);
        });

        foreach (['reservations', 'demandes_visa', 'inscriptions'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->foreignId('dossier_id')->nullable()->after('client_id')->constrained('dossiers')->nullOnDelete();
            });
        }

        // Regroupements proposés que l'agence a écartés (« client|jour »)
        Schema::table('agencies', function (Blueprint $t) {
            $t->json('regroupements_ignores')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agencies', fn (Blueprint $t) => $t->dropColumn('regroupements_ignores'));
        foreach (['reservations', 'demandes_visa', 'inscriptions'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropConstrainedForeignId('dossier_id');
            });
        }
        Schema::dropIfExists('dossiers');
    }
};
