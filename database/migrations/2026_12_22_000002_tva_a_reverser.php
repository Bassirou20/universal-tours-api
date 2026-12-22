<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TVA à reverser (2026-12-22) : chaque vente avec TVA crée une dépense « TVA à reverser »
 * au fournisseur de la TVA (le Trésor public, sauf autre choix de l'agence), à régler
 * jusqu'à la déclaration. Les demandes de visa ont aussi de la TVA : la dépense doit
 * pouvoir s'y rattacher.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('depenses', function (Blueprint $table) {
            $table->foreignId('demande_visa_id')->nullable()->after('reservation_id')->constrained('demandes_visa')->nullOnDelete();
        });
        Schema::table('agencies', function (Blueprint $table) {
            $table->foreignId('tva_fournisseur_id')->nullable()->after('tva_taux')->constrained('fournisseurs')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('agencies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tva_fournisseur_id');
        });
        Schema::table('depenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('demande_visa_id');
        });
    }
};
