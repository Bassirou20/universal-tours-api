<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fichiers joints à une tâche (un devis du fournisseur, une capture, la liste des passagers).
 * Le fichier est chiffré sur le disque privé : jamais d'adresse directe (voir App\Models\TacheFichier).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tache_fichiers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('agency_id')->constrained('agencies')->cascadeOnDelete();
            $t->foreignId('tache_id')->constrained('taches')->cascadeOnDelete();
            $t->string('path');
            $t->string('disk', 30)->default('local');
            $t->string('original_name', 150);
            $t->string('mime_type', 150)->nullable();
            $t->unsignedInteger('size')->default(0);
            $t->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['tache_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tache_fichiers');
    }
};
