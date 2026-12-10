<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Détails de prestation pour les réservations HÔTEL et VOITURE.
 *
 * Même principe que reservation_flight_details / reservation_assurances /
 * reservation_evisa_details : une ligne de détails par réservation.
 *
 * Migration purement ADDITIVE : deux nouvelles tables, aucune table existante
 * modifiée, aucune donnée touchée. Les réservations hôtel/voiture déjà
 * enregistrées restent valides (elles n'ont simplement pas de détails).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservation_hotel_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agency_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reservation_id')->unique()->constrained()->cascadeOnDelete();

            $table->string('etablissement', 150)->nullable();
            $table->string('ville', 100)->nullable();
            $table->date('date_arrivee');
            $table->date('date_depart');
            $table->unsignedSmallInteger('nb_chambres')->default(1);
            $table->string('type_chambre', 60)->nullable();
            $table->string('pension', 60)->nullable();
            $table->string('numero_confirmation', 80)->nullable();

            $table->timestamps();

            $table->index(['agency_id', 'date_arrivee']);
        });

        Schema::create('reservation_car_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agency_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reservation_id')->unique()->constrained()->cascadeOnDelete();

            $table->string('vehicule', 150)->nullable();
            $table->date('date_prise');
            $table->date('date_restitution');
            $table->string('lieu_prise', 150)->nullable();
            $table->string('lieu_restitution', 150)->nullable();
            $table->unsignedSmallInteger('nb_vehicules')->default(1);
            $table->boolean('avec_chauffeur')->default(false);
            $table->string('numero_confirmation', 80)->nullable();

            $table->timestamps();

            $table->index(['agency_id', 'date_prise']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation_car_details');
        Schema::dropIfExists('reservation_hotel_details');
    }
};
