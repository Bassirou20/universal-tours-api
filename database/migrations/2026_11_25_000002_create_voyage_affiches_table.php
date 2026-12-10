<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Affiches créées par l'agence, jointes aux annonces de ses voyages. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voyage_affiches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('agency_id')->constrained('agencies');
            $t->foreignId('voyage_id')->constrained('voyages')->cascadeOnDelete();
            // Affiche d'une date précise ; vide : valable pour tout le voyage
            $t->foreignId('depart_id')->nullable()->constrained('voyage_departs')->nullOnDelete();
            $t->string('path');
            $t->string('apercu_path');
            $t->string('nom', 150);
            $t->unsignedInteger('taille');
            $t->unsignedSmallInteger('largeur');
            $t->unsignedSmallInteger('hauteur');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voyage_affiches');
    }
};
