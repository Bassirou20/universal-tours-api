<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Production d'un départ : ses prestations à réserver chez les fournisseurs (statut, option,
 * bon d'échange), ce qu'il faut au carnet de voyage (programme, informations, contact) et au
 * contrôle des papiers des voyageurs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('depart_prestations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('agency_id')->constrained('agencies');
            $t->foreignId('depart_id')->constrained('voyage_departs')->cascadeOnDelete();
            // Vide : pour tout le groupe. Sinon, pour les voyageurs d'une seule inscription.
            $t->foreignId('inscription_id')->nullable()->constrained('inscriptions')->nullOnDelete();
            $t->string('categorie', 30);
            $t->string('libelle', 190);
            $t->string('detail', 190)->nullable();
            $t->date('date_debut')->nullable();
            $t->date('date_fin')->nullable();
            $t->string('heure', 5)->nullable();
            $t->string('lieu', 190)->nullable();
            $t->foreignId('fournisseur_id')->nullable()->constrained('fournisseurs')->nullOnDelete();
            $t->string('fournisseur_nom', 150)->nullable();
            $t->string('statut', 20)->default('a_reserver'); // a_reserver | en_attente | option | reservee
            $t->date('option_jusqu_au')->nullable();
            $t->string('numero_confirmation', 100)->nullable();
            $t->text('remarques')->nullable(); // imprimées sur le bon d'échange
            // Prix d'achat : jamais copié ici, c'est le montant de la dépense du départ
            $t->foreignId('depense_id')->nullable()->constrained('depenses')->nullOnDelete();
            $t->string('bon_numero', 40)->nullable();
            $t->string('bon_destinataire', 150)->nullable();
            $t->timestamp('bon_emis_le')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['agency_id', 'bon_numero']);
            $t->index(['depart_id', 'statut']);
        });

        Schema::table('voyages', function (Blueprint $t) {
            $t->json('programme')->nullable()->after('description'); // [{titre, texte}], un par jour
            $t->text('infos_pratiques')->nullable()->after('conditions');
            $t->boolean('passeport_requis')->default(false)->after('infos_pratiques');
        });
        DB::table('voyages')->whereIn('categorie', ['Oumrah', 'Omra', 'Oumra', 'Hajj'])->update(['passeport_requis' => true]);

        Schema::table('voyage_departs', fn (Blueprint $t) => $t->string('contact_sur_place', 190)->nullable()->after('rendez_vous'));
        Schema::table('inscription_voyageurs', function (Blueprint $t) {
            $t->date('passeport_expiration')->nullable()->after('passeport_numero');
            $t->string('nationalite', 60)->nullable()->after('date_naissance');
        });
    }

    public function down(): void
    {
        Schema::table('inscription_voyageurs', fn (Blueprint $t) => $t->dropColumn(['passeport_expiration', 'nationalite']));
        Schema::table('voyage_departs', fn (Blueprint $t) => $t->dropColumn('contact_sur_place'));
        Schema::table('voyages', fn (Blueprint $t) => $t->dropColumn(['programme', 'infos_pratiques', 'passeport_requis']));
        Schema::dropIfExists('depart_prestations');
    }
};
