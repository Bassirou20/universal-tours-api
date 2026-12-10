<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dossier e-visa : pièces justificatives rattachées à une demande (réservation
 * de type evisa). Chaque pièce est stockée sur un disque PRIVÉ et ne peut être
 * téléchargée que via un endpoint authentifié + scellé par tenant.
 *
 *  - agency_id      : isolation multi-tenant (BelongsToAgency)
 *  - reservation_id : la demande e-visa propriétaire (cascade)
 *  - client_id      : dénormalisé → liste « tous les passeports de ce client »
 *                     sans jointure (nullOnDelete pour ne pas perdre la pièce)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('evisa_documents', function (Blueprint $table) {
            $table->id();

            $table->foreignId('agency_id')
                  ->constrained('agencies')
                  ->cascadeOnDelete();

            $table->foreignId('reservation_id')
                  ->constrained('reservations')
                  ->cascadeOnDelete();

            $table->foreignId('client_id')
                  ->nullable()
                  ->constrained('clients')
                  ->nullOnDelete();

            // passeport | photo_identite | justificatif_voyage | formulaire | autre
            $table->string('type', 40)->default('autre');
            $table->string('label', 150)->nullable();

            // Stockage privé
            $table->string('path');
            $table->string('disk', 30)->default('local');
            $table->string('original_name')->nullable();
            $table->string('mime_type', 120)->nullable();
            $table->unsignedBigInteger('size')->nullable();

            // en_attente | recu | valide | rejete
            $table->string('statut', 20)->default('en_attente');

            $table->foreignId('uploaded_by')
                  ->nullable()
                  ->constrained('users')
                  ->nullOnDelete();

            $table->text('notes')->nullable();

            $table->timestamps();

            $table->index('agency_id');
            $table->index('reservation_id');
            $table->index('client_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('evisa_documents');
    }
};
