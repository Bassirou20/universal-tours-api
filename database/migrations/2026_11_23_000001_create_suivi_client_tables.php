<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lien de suivi client (sans compte) :
 *  - liens_suivi     : un lien secret par réservation ou demande de visa
 *  - documents_suivi : documents remis au client par l'agence, et justificatifs
 *                      de paiement envoyés par le client
 *  - evisa_documents : pièces déposées par le client, motif de refus visible par lui
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('liens_suivi', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agency_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reservation_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('demande_visa_id')->nullable()->constrained('demandes_visa')->cascadeOnDelete();
            // Recherche par empreinte ; le secret lui-même est chiffré (APP_KEY)
            $table->char('token_hash', 64)->unique();
            $table->text('token_chiffre');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('envoye_le')->nullable();
            $table->string('envoye_par_canal', 20)->nullable();
            $table->timestamp('premiere_ouverture')->nullable();
            $table->timestamp('derniere_ouverture')->nullable();
            $table->unsignedInteger('ouvertures')->default(0);
            $table->timestamp('desactive_le')->nullable();
            $table->timestamps();
            $table->index(['reservation_id', 'desactive_le']);
            $table->index(['demande_visa_id', 'desactive_le']);
        });

        Schema::create('documents_suivi', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agency_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reservation_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('demande_visa_id')->nullable()->constrained('demandes_visa')->cascadeOnDelete();
            $table->foreignId('lien_id')->nullable()->constrained('liens_suivi')->nullOnDelete();
            $table->string('origine', 10);                 // agence | client
            $table->string('categorie', 30);               // billet, voucher, … | justificatif_paiement
            $table->string('label', 150)->nullable();
            $table->string('path');
            $table->string('disk', 20)->default('local');
            $table->string('original_name')->nullable();
            $table->string('mime_type', 100)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->boolean('visible_client')->default(true);
            // Justificatif de paiement
            $table->decimal('montant', 14, 2)->nullable();
            $table->string('statut', 20)->nullable();      // en_verification | valide | refuse
            $table->string('motif', 300)->nullable();
            $table->foreignId('paiement_id')->nullable()->constrained('paiements')->nullOnDelete();
            $table->foreignId('traite_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('traite_le')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['reservation_id', 'origine']);
            $table->index(['demande_visa_id', 'origine']);
        });

        Schema::table('evisa_documents', function (Blueprint $table) {
            $table->boolean('depose_par_client')->default(false)->after('uploaded_by');
            // Distinct de `notes` (interne à l'agence) : ce texte est montré au client
            $table->string('motif_rejet', 300)->nullable()->after('depose_par_client');
        });
    }

    public function down(): void
    {
        Schema::table('evisa_documents', function (Blueprint $table) {
            $table->dropColumn(['depose_par_client', 'motif_rejet']);
        });
        Schema::dropIfExists('documents_suivi');
        Schema::dropIfExists('liens_suivi');
    }
};
