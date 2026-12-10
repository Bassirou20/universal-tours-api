<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Module de cotation (voyages de groupe : excursions, circuits, Oumrah…).
 *
 * - cotations        : un dossier de cotation (ou un MODÈLE réutilisable si is_modele)
 * - cotation_lignes  : les lignes de coût fournisseur (fixes ou variables)
 *
 * Le prix de vente est calculé par App\Services\CotationCalculator ; prix_par_pax
 * et prix_total sont conservés en base pour l'affichage des listes.
 * Migration purement additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cotations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agency_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('reservation_id')->nullable()->constrained()->nullOnDelete();

            $table->string('reference', 40)->nullable();
            $table->boolean('is_modele')->default(false);
            $table->string('titre', 200);
            $table->string('destination', 150)->nullable();
            $table->date('date_debut')->nullable();
            $table->date('date_fin')->nullable();

            // Paramètres de calcul (repris du fichier de cotation Excel)
            $table->unsignedSmallInteger('pax_payants')->default(1);
            $table->unsignedSmallInteger('gratuites')->default(0);
            $table->decimal('taux_eur', 10, 3)->default(655.957);
            $table->decimal('marge_pct', 6, 2)->default(18);        // appliquée sur le coût complet
            $table->decimal('commission_pct', 6, 2)->default(0);    // apporteur, sur coût + marge
            $table->decimal('frais_dossier', 14, 2)->default(75000);
            $table->decimal('imprevus', 14, 2)->default(50000);     // montant fixe par dossier
            $table->unsignedInteger('arrondi')->default(5000);      // arrondi supérieur du prix / pax

            $table->date('valide_jusqu_au')->nullable();
            $table->string('statut', 20)->default('brouillon');     // brouillon|envoyee|acceptee|refusee|expiree
            $table->text('conditions')->nullable();                 // visible par le client (PDF)
            $table->text('notes')->nullable();                      // interne

            $table->decimal('prix_par_pax', 14, 2)->default(0);
            $table->decimal('prix_total', 14, 2)->default(0);

            $table->timestamps();
            $table->softDeletes();

            $table->index(['agency_id', 'is_modele', 'statut']);
        });

        Schema::create('cotation_lignes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agency_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cotation_id')->constrained()->cascadeOnDelete();

            $table->unsignedSmallInteger('position')->default(0);
            $table->string('categorie', 60);
            $table->string('prestation', 255);
            $table->string('fournisseur', 150)->nullable();
            $table->string('unite', 30)->nullable();
            $table->decimal('quantite', 10, 2)->default(1);
            $table->decimal('cout_unitaire', 14, 2)->default(0);
            $table->string('type', 10)->default('variable');        // fixe | variable
            $table->string('statut', 20)->default('a_confirmer');   // a_negocier | a_confirmer | confirme
            $table->string('note', 255)->nullable();                // interne

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cotation_lignes');
        Schema::dropIfExists('cotations');
    }
};
