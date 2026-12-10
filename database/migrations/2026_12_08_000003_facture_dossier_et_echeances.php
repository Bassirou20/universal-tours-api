<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Facture unique d'un dossier, paiement en plusieurs fois, lien de suivi d'un dossier.
 *
 *  - factures.dossier_id : la facture du dossier (nature « groupe ») ;
 *  - factures.groupe_id  : la facture d'un achat regroupée dans celle de son dossier ;
 *  - paiements.lot       : les parts d'un même paiement réparti sur les achats du dossier ;
 *  - facture_echeances   : les dates et montants à payer d'une facture ;
 *  - voyage_departs.plan_paiement : le plan proposé aux inscrits d'un départ ;
 *  - liens_suivi.dossier_id et documents_suivi.dossier_id : le suivi d'un dossier entier.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('factures', function (Blueprint $t) {
            $t->foreignId('dossier_id')->nullable()->after('inscription_id')->constrained('dossiers')->nullOnDelete();
            $t->foreignId('groupe_id')->nullable()->after('dossier_id')->constrained('factures')->nullOnDelete();
        });

        Schema::table('paiements', function (Blueprint $t) {
            $t->uuid('lot')->nullable()->after('facture_id')->index();
        });

        Schema::create('facture_echeances', function (Blueprint $t) {
            $t->id();
            $t->foreignId('agency_id')->constrained()->cascadeOnDelete();
            $t->foreignId('facture_id')->constrained('factures')->cascadeOnDelete();
            $t->unsignedTinyInteger('position');
            $t->date('date_echeance');
            $t->decimal('montant', 14, 2);
            $t->string('libelle', 100)->nullable();
            // Échéance venue d'une facture d'achat quand elle a été regroupée (pour la lui rendre)
            $t->foreignId('facture_origine_id')->nullable()->constrained('factures')->nullOnDelete();
            $t->timestamps();
            $t->index(['facture_id', 'position']);
            $t->index(['agency_id', 'date_echeance']);
        });

        Schema::table('voyage_departs', function (Blueprint $t) {
            $t->json('plan_paiement')->nullable()->after('prix');
        });

        Schema::table('liens_suivi', function (Blueprint $t) {
            $t->foreignId('dossier_id')->nullable()->after('demande_visa_id')->constrained('dossiers')->cascadeOnDelete();
            $t->index(['dossier_id', 'desactive_le']);
        });

        Schema::table('documents_suivi', function (Blueprint $t) {
            $t->foreignId('dossier_id')->nullable()->after('demande_visa_id')->constrained('dossiers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('documents_suivi', function (Blueprint $t) {
            $t->dropConstrainedForeignId('dossier_id');
        });
        Schema::table('liens_suivi', function (Blueprint $t) {
            // La clé étrangère d'abord : MySQL garde l'index tant qu'elle s'en sert
            $t->dropForeign(['dossier_id']);
            $t->dropIndex(['dossier_id', 'desactive_le']);
            $t->dropColumn('dossier_id');
        });
        Schema::table('voyage_departs', function (Blueprint $t) {
            $t->dropColumn('plan_paiement');
        });
        Schema::dropIfExists('facture_echeances');
        Schema::table('paiements', function (Blueprint $t) {
            $t->dropIndex(['lot']);
            $t->dropColumn('lot');
        });
        Schema::table('factures', function (Blueprint $t) {
            $t->dropConstrainedForeignId('groupe_id');
            $t->dropConstrainedForeignId('dossier_id');
        });
    }
};
