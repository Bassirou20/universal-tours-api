<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Module Voyages, séparé des réservations :
 * voyage (programme et tarifs), départ (date, places), inscription (client, prix figé, facture).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voyages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('agency_id')->constrained('agencies');
            $t->string('categorie', 60);
            $t->string('nom', 150);
            $t->string('destination', 150)->nullable();
            $t->string('duree', 60)->nullable();
            $t->text('description')->nullable();
            $t->text('inclus')->nullable();
            $t->text('conditions')->nullable();
            $t->boolean('actif')->default(true);
            $t->timestamps();
            $t->softDeletes();
            $t->index(['agency_id', 'categorie']);
        });

        Schema::create('voyage_tarifs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('agency_id')->constrained('agencies');
            $t->foreignId('voyage_id')->constrained('voyages')->cascadeOnDelete();
            $t->string('libelle', 100);
            $t->decimal('prix', 12, 2);
            // Places occupées par unité vendue : 1 par défaut, 2 pour un couple, 0 pour un bébé sans place
            $t->unsignedTinyInteger('personnes')->default(1);
            $t->unsignedSmallInteger('position')->default(0);
            $t->boolean('actif')->default(true);
            $t->timestamps();
        });

        Schema::create('voyage_departs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('agency_id')->constrained('agencies');
            $t->foreignId('voyage_id')->constrained('voyages');
            $t->date('date_depart');
            $t->date('date_retour')->nullable();
            $t->string('rendez_vous', 190)->nullable();
            $t->unsignedSmallInteger('places')->nullable(); // null = sans limite
            $t->date('date_limite')->nullable();
            $t->string('statut', 20)->default('ouvert'); // ouvert | ferme | annule
            $t->boolean('prive')->default(false); // date à la demande d'un client
            $t->json('prix')->nullable(); // prix propres à ce départ : {tarif_id: prix}
            $t->text('notes')->nullable();
            $t->timestamp('annule_le')->nullable();
            $t->string('motif_annulation', 500)->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['agency_id', 'date_depart']);
        });

        Schema::create('inscriptions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('agency_id')->constrained('agencies');
            $t->foreignId('depart_id')->constrained('voyage_departs');
            $t->foreignId('client_id')->constrained('clients');
            $t->string('reference', 40)->nullable();
            $t->string('cle', 64)->nullable(); // un double clic ne crée pas deux inscriptions
            $t->string('statut', 20)->default('inscrit'); // inscrit | attente | annulee
            $t->unsignedSmallInteger('nb_places')->default(0);
            $t->decimal('remise', 12, 2)->default(0);
            $t->decimal('montant_total', 12, 2)->default(0); // prix convenu
            $t->decimal('montant_du', 12, 2)->default(0);    // facturé : 0 en attente, pénalité si annulée
            $t->decimal('penalite', 12, 2)->default(0);
            $t->text('notes')->nullable();
            $t->timestamp('place_gardee_jusqu_au')->nullable();
            $t->timestamp('alerte_place_le')->nullable();
            $t->timestamp('annulee_le')->nullable();
            $t->string('motif_annulation', 500)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['agency_id', 'reference']);
            $t->unique(['agency_id', 'cle']);
            $t->index(['depart_id', 'statut']);
        });

        Schema::create('inscription_lignes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('agency_id')->constrained('agencies');
            $t->foreignId('inscription_id')->constrained('inscriptions')->cascadeOnDelete();
            $t->foreignId('tarif_id')->nullable()->constrained('voyage_tarifs')->nullOnDelete();
            // Copie figée du tarif au moment de l'inscription
            $t->string('libelle', 100);
            $t->decimal('prix_unitaire', 12, 2);
            $t->unsignedTinyInteger('personnes')->default(1);
            $t->unsignedSmallInteger('quantite');
            $t->timestamps();
        });

        Schema::create('inscription_voyageurs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('agency_id')->constrained('agencies');
            $t->foreignId('inscription_id')->constrained('inscriptions')->cascadeOnDelete();
            $t->unsignedSmallInteger('position')->default(0);
            $t->string('nom', 100);
            $t->string('prenom', 100)->nullable();
            $t->string('telephone', 40)->nullable();
            $t->date('date_naissance')->nullable();
            $t->string('passeport_numero', 40)->nullable();
            $t->string('remarques', 500)->nullable();
            $t->timestamps();
        });

        Schema::table('factures', function (Blueprint $t) {
            $t->foreignId('inscription_id')->nullable()->after('demande_visa_id')->constrained('inscriptions');
        });
        Schema::table('depenses', function (Blueprint $t) {
            $t->foreignId('depart_id')->nullable()->after('reservation_id')->constrained('voyage_departs')->nullOnDelete();
        });
        Schema::table('agencies', function (Blueprint $t) {
            $t->json('voyage_reglages')->nullable()->after('cotation_reglages');
        });
    }

    public function down(): void
    {
        Schema::table('agencies', fn (Blueprint $t) => $t->dropColumn('voyage_reglages'));
        Schema::table('depenses', function (Blueprint $t) {
            $t->dropConstrainedForeignId('depart_id');
        });
        Schema::table('factures', function (Blueprint $t) {
            $t->dropConstrainedForeignId('inscription_id');
        });
        foreach (['inscription_voyageurs', 'inscription_lignes', 'inscriptions', 'voyage_departs', 'voyage_tarifs', 'voyages'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
